<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;
use function str_starts_with;
use function strlen;

/**
 * The issuer data of a tenant (contract §4, FR-002). Every field may be missing while the issuer is being set up;
 * {@see self::missingFields()} lists the required ones still missing, and issuing is refused (INV_003) until none is.
 * The IBAN is a plain value here: the kit's storage seals it, a host provider keeps it however it wants.
 */
final readonly class IssuerProfile
{
    /** Required fields, in the order of the issuer form. */
    public const REQUIRED = ['legal_name', 'tax_id', 'address_line1', 'postal_code', 'city', 'country'];

    /** Largest logo data URI (512 KiB). */
    public const MAX_LOGO = 524_288;

    /**
     * @throws InvalidArgumentException a field out of its rule
     */
    public function __construct(
        public ?string $legalName,
        public ?TaxId $taxId,
        public ?PostalAddress $address,
        public ?string $tradeName = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?Iban $iban = null,
        public ?string $bic = null,
        public ?string $accountHolder = null,
        public int $paymentTermsDays = 30,
        public ?string $defaultNotes = null,
        public ?string $legalFooter = null,
        public ?Percent $defaultWithholding = null,
        public ?string $logoDataUri = null,
    ) {
        Text::optionalLine($legalName, 200, 'A legal name');
        Text::optionalLine($tradeName, 200, 'A trade name');
        if ($email !== null && !Text::isEmail($email)) {
            throw new InvalidArgumentException('Not an e-mail address.');
        }
        Text::optionalLine($phone, 40, 'A phone number');
        if ($bic !== null && preg_match('/\A[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?\z/D', $bic) !== 1) {
            throw new InvalidArgumentException('A BIC is 8 or 11 characters.');
        }
        Text::optionalLine($accountHolder, 200, 'An account holder');
        if ($paymentTermsDays < 0 || $paymentTermsDays > 365) {
            throw new InvalidArgumentException('Payment terms are 0 to 365 days.');
        }
        Text::optionalText($defaultNotes, 2000, 'Default notes');
        Text::optionalText($legalFooter, 2000, 'A legal footer');
        if ($logoDataUri !== null && (strlen($logoDataUri) > self::MAX_LOGO || preg_match('#\Adata:image/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+\z#D', $logoDataUri) !== 1 || str_starts_with($logoDataUri, 'data:image/svg'))) {
            throw new InvalidArgumentException('A logo is a PNG, JPEG, GIF or WebP data URI of at most 512 KiB.');
        }
    }

    /**
     * The required fields still missing (form field names), empty when the issuer can issue.
     *
     * @return list<string>
     */
    public function missingFields(): array
    {
        $present = [
            'legal_name'    => $this->legalName !== null,
            'tax_id'        => $this->taxId instanceof TaxId,
            'address_line1' => $this->address?->line1 !== null,
            'postal_code'   => $this->address?->postalCode !== null,
            'city'          => $this->address?->city !== null,
            'country'       => $this->address instanceof PostalAddress,
        ];
        $missing = [];
        foreach (self::REQUIRED as $field) {
            if (!$present[$field]) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    /**
     * The issuer's country (null when the address is missing).
     */
    public function country(): ?string
    {
        return $this->address?->country;
    }
}
