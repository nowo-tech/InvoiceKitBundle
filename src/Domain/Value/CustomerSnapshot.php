<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;

use function in_array;

/**
 * The customer data copied onto an invoice (typed on the draft or given by the host's customer port; frozen at issue;
 * redacted after the retention period): legal name, tax id (required for a business at issue), address, e-mail, kind,
 * natural person, recargo de equivalencia flag (used from block B) and locale.
 */
final readonly class CustomerSnapshot
{
    /** Locales of the kit's documents. */
    public const LOCALES = ['en', 'es', 'it', 'fr', 'pt', 'de', 'nl'];

    /**
     * @throws InvalidArgumentException a field out of its rule
     */
    public function __construct(
        public string $legalName,
        public PostalAddress $address,
        public ?TaxId $taxId = null,
        public ?string $email = null,
        public CustomerKind $kind = CustomerKind::Business,
        public bool $naturalPerson = false,
        public bool $equivalenceSurcharge = false,
        public ?string $locale = null,
    ) {
        Text::line($legalName, 200, 'A customer name');
        if ($email !== null && !Text::isEmail($email)) {
            throw new InvalidArgumentException('Not an e-mail address.');
        }
        if ($locale !== null && !in_array($locale, self::LOCALES, true)) {
            throw new InvalidArgumentException('A document locale is one of en, es, it, fr, pt, de, nl.');
        }
    }
}
