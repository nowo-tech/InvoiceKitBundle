<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api;

use JsonException;
use Nowo\InvoiceKitBundle\Api\InvoiceApiCall;
use Nowo\InvoiceKitBundle\Api\InvoiceApiCode;
use Nowo\InvoiceKitBundle\Api\InvoiceApiOperation;
use Nowo\InvoiceKitBundle\Api\InvoiceApiOperations;
use Nowo\InvoiceKitBundle\Api\InvoiceApiPrincipal;
use Nowo\InvoiceKitBundle\Api\InvoiceApiResult;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_is_list;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function preg_match;
use function str_ends_with;
use function strtolower;
use function substr;
use function trim;
use function urldecode;

use const JSON_THROW_ON_ERROR;

/**
 * The JSON API (`/invoicing/v1`): builds an {@see InvoiceApiCall} from the request (principal from the authenticator,
 * tenant from the tenant resolver, route and query parameters — repeated query keys become lists —, the JSON body,
 * `Idempotency-Key`, `If-Match`) and writes the operations layer's answer. Writes with a body need
 * `application/json` (415 `INPUT_002`). `GET /invoices/{id}/pdf` streams the stored PDF. Stateless.
 */
final readonly class InvoiceApiController
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private InvoiceApiOperations $operations, private InvoiceApiAuthenticatorInterface $authenticator, private InvoiceTenantResolverInterface $tenants)
    {
    }

    /**
     * Handles one API request.
     */
    public function handle(Request $request): Response
    {
        $name      = $request->attributes->get(InvoiceApiRouteLoader::OPERATION);
        $operation = InvoiceApiOperation::from(is_string($name) ? $name : '');
        $principal = $this->authenticator->authenticate($request);
        $tenant    = $this->tenants->current();
        if (!$principal instanceof InvoiceApiPrincipal || !$tenant instanceof TenantRef) {
            return $this->json(InvoiceApiResult::error(404, InvoiceApiCode::NOT_FOUND, 'Not found.'));
        }
        $body = [];
        if (in_array($request->getMethod(), ['POST', 'PATCH'], true)) {
            // The media type itself (parameters such as charset after `;` ignored), never a substring of the header.
            if (strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0])) !== 'application/json') {
                return $this->json(InvoiceApiResult::error(415, InvoiceApiCode::MEDIA_TYPE, 'The body must be application/json.'));
            }
            try {
                $decoded = trim($request->getContent()) === '' ? [] : json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $decoded = null;
            }
            if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                return $this->json(InvoiceApiResult::error(422, InvoiceApiCode::INPUT, 'The input is invalid.', ['errors' => ['_' => 'error.json']]));
            }
            /** @var array<string, mixed> $decoded */
            $body = $decoded;
        }
        $query  = $request->server->get('QUERY_STRING');
        $params = $this->query(is_string($query) ? $query : '');
        foreach (['id', 'type'] as $key) {
            $value = $request->attributes->get($key);
            if (is_string($value)) {
                $params[$key] = $value;
            }
        }
        $ifMatch = preg_match('/\A\s*(?:W\/)?"?([0-9]{1,9})"?\s*\z/D', (string) $request->headers->get('If-Match'), $m) === 1 ? (int) $m[1] : null;
        $key     = $request->headers->get('Idempotency-Key');
        $call    = new InvoiceApiCall($operation, $principal, $tenant, $params, $body, $key, $ifMatch);
        if ($operation !== InvoiceApiOperation::InvoicePdf) {
            return $this->json($this->operations->run($call));
        }
        $pdf = $this->operations->document($call);
        if ($pdf instanceof InvoiceApiResult) {
            return $this->json($pdf);
        }

        return new Response($pdf->bytes, 200, [
            'Content-Type'           => 'application/pdf',
            'Content-Disposition'    => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $pdf->fileName),
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The query parameters; a key repeated, or written `key[]`, gives a list.
     *
     * @return array<string, list<string>|string>
     */
    private function query(string $query): array
    {
        $params = [];
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            $name  = urldecode($parts[0]);
            $value = urldecode($parts[1] ?? '');
            $list  = str_ends_with($name, '[]');
            $name  = $list ? substr($name, 0, -2) : $name;
            if ($name === '') {
                continue;
            }
            $previous = $params[$name] ?? null;
            if (is_array($previous)) {
                $previous[]    = $value;
                $params[$name] = $previous;
            } elseif (is_string($previous)) {
                $params[$name] = [$previous, $value];
            } else {
                $params[$name] = $list ? [$value] : $value;
            }
        }

        return $params;
    }

    /**
     * The JSON response of an answer.
     */
    private function json(InvoiceApiResult $result): JsonResponse
    {
        $response = new JsonResponse($result->body, $result->status, $result->headers);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
