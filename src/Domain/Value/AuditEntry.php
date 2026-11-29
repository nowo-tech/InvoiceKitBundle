<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use DateTimeImmutable;
use InvalidArgumentException;

use function preg_match;

/**
 * One audit entry (FR-015): tenant, actor, action key (`invoice.*`), the invoice id and number, the channel and only
 * counts, codes and field names in `$data` — never line text, amounts, IBANs or customer data.
 */
final readonly class AuditEntry
{
    /**
     * @param array<string, bool|int|string|list<string>> $data counts, codes and field names only
     *
     * @throws InvalidArgumentException a malformed action key
     */
    public function __construct(
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public string $action,
        public DateTimeImmutable $at,
        public ?string $invoiceId = null,
        public ?string $number = null,
        public array $data = [],
        public string $channel = 'web',
    ) {
        if (preg_match('/\Ainvoice\.[a-z_.]{1,60}\z/D', $action) !== 1) {
            throw new InvalidArgumentException('An audit action is invoice.<key>.');
        }
    }
}
