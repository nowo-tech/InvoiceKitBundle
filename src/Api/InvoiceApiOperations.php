<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

use Closure;
use DateTimeZone;
use Nowo\InvoiceKitBundle\Application\DeliveryService;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftService;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerService;
use Nowo\InvoiceKitBundle\Application\InvoiceReader;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceRateLimiterInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Model\IdempotencyRecord;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceFeatureGateInterface;
use Nowo\InvoiceKitBundle\Domain\Read\StoredPdf;
use Nowo\TransactionContract\ConcurrencyConflict;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_is_list;
use function array_map;
use function bin2hex;
use function count;
use function hash;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_encode;
use function ksort;
use function preg_match;
use function random_bytes;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * The operations layer (contract §15, docs/API.md): checks the call in the documented order (reach, feature gate,
 * grant, person, rate limit, write headers, idempotency replay), runs the application service bound to a per-call
 * {@see ApiCaller}, and answers every outcome as an {@see InvoiceApiResult} (domain refusals never throw). Stateless.
 */
final readonly class InvoiceApiOperations implements InvoiceApiOperationsInterface
{
    /** Static messages per code (no id, name or amount). */
    private const MESSAGES = [
        InvoiceApiCode::NOT_FOUND            => 'Not found.',
        InvoiceApiCode::DENIED               => 'Not found.',
        InvoiceApiCode::TOKEN                => 'The token does not allow this operation.',
        InvoiceApiCode::INPUT                => 'The input is invalid.',
        InvoiceApiCode::IDEMPOTENCY_MISSING  => 'An Idempotency-Key header of 1 to 128 visible characters is required.',
        InvoiceApiCode::IDEMPOTENCY_MISMATCH => 'The Idempotency-Key was used with another request.',
        InvoiceApiCode::VERSION              => 'An If-Match header with the version is required.',
        InvoiceApiCode::RATE                 => 'Too many requests.',
        InvoiceApiCode::CONFLICT             => 'The write met a lock conflict. Retry later.',
        InvoiceApiCode::CONFLICT_COMMITTED   => 'The write met a lock conflict after part of it was committed.',
        'INV_001'                            => 'The invoice changed since it was read.',
        'INV_002'                            => 'Not allowed in the invoice\'s state.',
        'INV_003'                            => 'The invoice cannot be issued yet: data is missing.',
        'INV_004'                            => 'The series is unknown or unavailable.',
        'INV_005'                            => 'The number is taken by another series.',
        'INV_009'                            => 'Sending is unavailable.',
        'INV_011'                            => 'The document is not ready yet.',
        'INV_012'                            => 'The settings changed since they were read.',
        'INV_013'                            => 'The issue date is earlier than the series\' latest.',
        'INV_500'                            => 'The stored document cannot be served.',
    ];

    private LoggerInterface $logger;

    /**
     * Wires the collaborators (a null logger, as a missing `logger` service passes, discards the warnings).
     */
    public function __construct(
        private InvoiceDraftService $drafts,
        private InvoiceIssuerService $issuer,
        private DeliveryService $delivery,
        private InvoiceReader $reader,
        private InvoiceAccessCheckerInterface $access,
        private InvoiceFeatureGateInterface $gate,
        private InvoiceStoreInterface $store,
        private TransactionRunnerInterface $runner,
        private InvoiceRateLimiterInterface $limits,
        private ClockInterface $clock,
        private int $denyStatus = 404,
        private bool $allowFiscal = false,
        private int $retryAfter = 2,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * {@inheritDoc}
     */
    public function run(InvoiceApiCall $call): InvoiceApiResult
    {
        $result = $this->execute($call);

        return $result instanceof InvoiceApiResult ? $result : self::ok(['number' => $result->number, 'sha256' => $result->hash, 'bytes' => strlen($result->bytes)]);
    }

    /**
     * The stored PDF of `invoice.pdf` (the HTTP controller streams it), or the refusal.
     */
    public function document(InvoiceApiCall $call): StoredPdf|InvoiceApiResult
    {
        return $this->execute($call);
    }

    /**
     * Runs the checks and the operation.
     */
    private function execute(InvoiceApiCall $call): StoredPdf|InvoiceApiResult
    {
        $hash = $call->operation->writes() && $call->idempotencyKey !== null ? $this->hash($call) : null;
        try {
            $refused = $this->refusal($call);
            if ($refused instanceof InvoiceApiResult) {
                return $refused;
            }
            $replay = $hash === null ? null : $this->replay($call, $hash);
            if ($replay instanceof InvoiceApiResult) {
                return $replay;
            }

            return $this->dispatch($call, $hash);
        } catch (DuplicateRowException) {
            return ($hash === null ? null : $this->replay($call, $hash)) ?? $this->error(409, InvoiceApiCode::CONFLICT, ['Retry-After' => (string) $this->retryAfter, 'X-Conflict-Code' => InvoiceApiCode::CONFLICT]);
        } catch (NotAvailableException) {
            return $this->error(404, InvoiceApiCode::NOT_FOUND);
        } catch (AccessDeniedException) {
            return $this->error($this->denyStatus, InvoiceApiCode::DENIED);
        } catch (InvalidInputException $e) {
            return $this->error(422, $e->inputCode, [], ['errors' => $e->errors]);
        } catch (IssuerIncompleteException $e) {
            return $this->error(422, IssuerIncompleteException::CODE, [], ['missing' => $e->missing]);
        } catch (ConflictException $e) {
            return $this->error(409, $e->conflictCode, $e->retryAfter === null ? [] : ['Retry-After' => (string) $e->retryAfter], $e->details);
        } catch (InvoiceLockedException) {
            return $this->error(409, ConflictException::STATE);
        } catch (UnavailableException $e) {
            return $this->error(503, $e->unavailableCode);
        } catch (RateLimitedException $e) {
            return $this->error(429, InvoiceApiCode::RATE, ['Retry-After' => (string) $e->retryAfter]);
        } catch (ConcurrencyConflict $e) {
            return $e->committed
                ? $this->error(409, InvoiceApiCode::CONFLICT_COMMITTED, ['X-Conflict-Code' => InvoiceApiCode::CONFLICT_COMMITTED])
                : $this->error(409, InvoiceApiCode::CONFLICT, ['Retry-After' => (string) ($e->retryAfterSeconds() ?? $this->retryAfter), 'X-Conflict-Code' => InvoiceApiCode::CONFLICT]);
        } catch (DocumentTamperedException) {
            return $this->error(500, 'INV_500');
        }
    }

    /**
     * The checks before the operation, in order; null when it may run.
     *
     * @throws RateLimitedException `rate_limits.api`
     */
    private function refusal(InvoiceApiCall $call): ?InvoiceApiResult
    {
        $principal = $call->principal;
        $operation = $call->operation;
        if (!$principal->reach->allows($call->tenant) || !$this->gate->isEnabled($call->tenant)) {
            return $this->error(404, InvoiceApiCode::NOT_FOUND);
        }
        if (!$principal->grant->covers($operation) || ($operation->fiscal() && $principal->channel === InvoiceApiPrincipal::MCP && !$this->allowFiscal)) {
            return $this->error(403, InvoiceApiCode::TOKEN);
        }
        foreach ([$operation->writes() ? InvoicePermission::Issue : InvoicePermission::View, InvoicePermission::AmountsView] as $permission) {
            if (!$this->access->isGranted($permission, $call->tenant, $principal->actor)) {
                return $this->error($this->denyStatus, InvoiceApiCode::DENIED);
            }
        }
        $this->limits->consume(InvoiceRateLimiterInterface::API, $principal->tokenId !== null ? 'token|' . $principal->tokenId : $call->tenant->value . '|' . $principal->actor->value);
        if ($this->posts($operation) && ($call->idempotencyKey === null || preg_match('/\A[\x21-\x7E]{1,128}\z/D', $call->idempotencyKey) !== 1)) {
            return $this->error(400, InvoiceApiCode::IDEMPOTENCY_MISSING);
        }
        if ($operation->versioned() && $call->ifMatch === null) {
            return $this->error(412, InvoiceApiCode::VERSION);
        }

        return null;
    }

    /**
     * Runs the operation.
     */
    private function dispatch(InvoiceApiCall $call, ?string $hash): StoredPdf|InvoiceApiResult
    {
        $p      = $call->params;
        $b      = $call->body;
        $now    = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $caller = fn (?Closure $respond = null, ?string $claim = null): ApiCaller => new ApiCaller($call, $this->access, $this->store, $now, $hash, $respond, $claim);
        $id     = static fn (): string => ApiInput::id($p);
        $tenant = $call->tenant;

        switch ($call->operation) {
            case InvoiceApiOperation::InvoicesList:
                $list = $this->reader->as($caller())->list(ApiInput::listQuery($p));

                return self::ok(array_map(ApiPresenter::row(...), $list->items), 200, ['page' => $list->page, 'per_page' => $list->perPage, 'total' => $list->total]);
            case InvoiceApiOperation::InvoiceGet:
                return self::ok(ApiPresenter::detail($this->reader->as($caller())->get($id())));
            case InvoiceApiOperation::InvoicePdf:
                return $this->reader->as($caller())->pdf($id());
            case InvoiceApiOperation::SeriesList:
                $type   = ApiInput::type($p);
                $reader = $this->reader->as($caller());

                return self::ok(array_map(ApiPresenter::series(...), $reader->series($type)), 200, ['in_use' => array_map(ApiPresenter::usage(...), $reader->seriesInUse($type))]);
            case InvoiceApiOperation::SeriesTotals:
                return self::ok(array_map(ApiPresenter::totals(...), $this->reader->as($caller())->totals(ApiInput::filter($p))));
            case InvoiceApiOperation::SourceLedger:
                return self::ok(ApiPresenter::ledger($this->reader->as($caller())->sourceLedger(ApiInput::source($p))));
            case InvoiceApiOperation::DraftCreate:
                [$input, $source] = ApiInput::draft($b, false);
                $respond          = fn (mixed $r): ?InvoiceApiResult => is_string($r) ? $this->created($call, $r, true) : null;
                $drafts           = $this->drafts->as($caller($respond));
                $newId            = $source === null ? $drafts->createBlank($input) : $drafts->createFromSource($source, $input);

                return $this->runner->read(fn (): InvoiceApiResult => $this->created($call, $newId, false));
            case InvoiceApiOperation::DraftUpdate:
                [$input] = ApiInput::draft($b, true);
                $target  = $id();
                $version = $this->drafts->as($caller(static fn (mixed $r): ?InvoiceApiResult => is_int($r) ? self::ok(['id' => $target, 'version' => $r]) : null))->update($target, $input, (int) $call->ifMatch);

                return self::ok(['id' => $target, 'version' => $version]);
            case InvoiceApiOperation::DraftDelete:
                $target = $id();
                $this->drafts->as($caller(static fn (mixed $r): InvoiceApiResult => self::ok(['id' => $target, 'deleted' => true])))->delete($target, (int) $call->ifMatch);

                return self::ok(['id' => $target, 'deleted' => true]);
            case InvoiceApiOperation::InvoiceIssue:
                $options = ApiInput::issue($b);
                $target  = $id();
                $respond = static fn (mixed $r): ?InvoiceApiResult => is_array($r) && count($r) === 3 && is_string($r[0]) && is_int($r[1]) ? self::ok(['id' => $target, 'number' => $r[0], 'version' => $r[1], 'pdf' => 'pending', 'verifactu' => 'off', 'warnings' => $r[2]]) : null;
                $outcome = $this->issuer->as($caller($respond))->issue($target, (int) $call->ifMatch, $options);

                return self::ok(['id' => $outcome->invoiceId, 'number' => $outcome->number, 'version' => $outcome->version, 'pdf' => $outcome->pdf->value, 'verifactu' => $outcome->verifactu->value, 'warnings' => $outcome->warnings]);
            default:
                $input   = ApiInput::send($b);
                $target  = $id();
                $respond = fn (mixed $r): ?InvoiceApiResult => $r === null ? self::ok(['id' => $target, 'number' => $this->store->invoice($tenant, $target)?->getNumber(), 'recipients' => count($input->recipients), 'mail_ref' => null]) : null;
                // The key is claimed in the send's first unit, with a nonce of this call, so a concurrent call with it
                // never mails twice (not even when this call's claim unit is replayed: ZEV-v-L1).
                $claim = bin2hex(random_bytes(16));
                try {
                    $sent = $this->delivery->as($caller($respond, $claim))->send($target, $input);
                } catch (UnavailableException $e) {
                    // The mail did not leave: free the key so the same request can be retried.
                    $this->release($call, $claim);

                    throw $e;
                }

                return self::ok(['id' => $sent->invoiceId, 'number' => $sent->number, 'recipients' => $sent->recipientCount, 'mail_ref' => $sent->mailRef]);
        }
    }

    /**
     * The answer of a created draft; inside its unit (`$flush`) the kit's changes are flushed first, so the version read
     * is the stored one.
     */
    private function created(InvoiceApiCall $call, string $id, bool $flush): InvoiceApiResult
    {
        if ($flush) {
            $this->store->flush();
        }

        return self::ok(['id' => $id, 'version' => $this->store->invoice($call->tenant, $id)?->getVersion()], 201);
    }

    /**
     * Deletes this call's pending claim of the key (the send's mail did not leave); another call's claim is kept. When
     * the database fails here, the claim stays pending until the purge (`api.idempotency_hours`): the key answers
     * `CONFLICT_001` meanwhile, never a second mail, and the call still answers its own `INV_009` (the release failure
     * never replaces it) and a warning is logged.
     */
    private function release(InvoiceApiCall $call, string $claim): void
    {
        try {
            $this->runner->write(function () use ($call, $claim): void { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $record = $this->store->idempotency($call->tenant, (string) $call->idempotencyKey, $call->operation->value);
                if ($record instanceof IdempotencyRecord && $record->isClaimedBy($claim)) {
                    $this->store->remove($record); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
                }
            });
        } catch (Throwable $e) {
            // Kept pending (see above): the UnavailableException the caller rethrows is the call's answer. The operator
            // is told why the key answers CONFLICT_001: the exception class and the operation only (audit ZEX-I4).
            $this->logger->warning('nowo_invoice_kit: the claim of an idempotency key could not be released; it stays pending until the purge.', ['exception' => $e::class, 'operation' => $call->operation->value]);
        }
    }

    /**
     * The stored outcome of the same key and operation: replayed for the same request, `IDEMP_002` for another one;
     * 409 `CONFLICT_001` + Retry-After while a send of the same key is still between its units; null when none is
     * stored.
     */
    private function replay(InvoiceApiCall $call, string $hash): ?InvoiceApiResult
    {
        $record = $this->runner->read(fn (): ?IdempotencyRecord => $this->store->idempotency($call->tenant, (string) $call->idempotencyKey, $call->operation->value));
        if (!$record instanceof IdempotencyRecord) {
            return null;
        }
        if ($record->getRequestHash() !== $hash) {
            return $this->error(422, InvoiceApiCode::IDEMPOTENCY_MISMATCH);
        }
        if ($record->isPending()) {
            return $this->error(409, InvoiceApiCode::CONFLICT, ['Retry-After' => (string) $this->retryAfter, 'X-Conflict-Code' => InvoiceApiCode::CONFLICT]);
        }
        $stored  = $record->getResponse();
        $status  = $stored['status'] ?? 200;
        $body    = $stored['body'] ?? [];
        $headers = $stored['headers'] ?? [];
        /** @var array<string, mixed> $body */
        $body = is_array($body) ? $body : [];
        /** @var array<string, string> $headers */
        $headers = is_array($headers) ? $headers : [];

        return new InvoiceApiResult(is_int($status) ? $status : 200, $body, ['Idempotent-Replayed' => 'true'] + $headers);
    }

    /**
     * Whether the operation is a POST (Idempotency-Key required).
     */
    private function posts(InvoiceApiOperation $operation): bool
    {
        return in_array($operation, [InvoiceApiOperation::DraftCreate, InvoiceApiOperation::InvoiceIssue, InvoiceApiOperation::InvoiceSend], true);
    }

    /**
     * The request hash: the operation and the canonical JSON of the parameters and the body.
     */
    private function hash(InvoiceApiCall $call): string
    {
        return hash('sha256', $call->operation->value . "\n" . json_encode(self::canonical(['params' => $call->params, 'body' => $call->body, 'version' => $call->ifMatch]), JSON_THROW_ON_ERROR));
    }

    /**
     * The value with every object's keys sorted.
     */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $one) {
            $out[$key] = self::canonical($one);
        }
        if (!array_is_list($out)) {
            ksort($out);
        }

        return $out;
    }

    /**
     * A success.
     *
     * @param array<string, mixed>|list<mixed> $data
     * @param array<string, mixed>|null $meta
     */
    private static function ok(array $data, int $status = 200, ?array $meta = null): InvoiceApiResult
    {
        return InvoiceApiResult::ok($data, $status, $meta);
    }

    /**
     * An error with its static message.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $details
     */
    private function error(int $status, string $code, array $headers = [], array $details = []): InvoiceApiResult
    {
        return InvoiceApiResult::error($status, $code, self::MESSAGES[$code] ?? 'The request cannot be completed.', $details, $headers);
    }
}
