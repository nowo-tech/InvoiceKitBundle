<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;

/**
 * The kit's stored issuer of a tenant (table `<prefix>invoice_issuer`, `issuer.storage: kit`, Q-IK-4): plain columns,
 * the IBAN sealed by the secret box (with its last four characters for lists).
 */
class IssuerRecord
{
    private int $version = 1;

    /**
     * @param array<string, string|null> $fields form field => value (legal_name, trade_name, tax_id, tax_id_key, tax_id_kind,
     *                                           country, address_line1, address_line2, postal_code, city, region, email,
     *                                           phone, bic, account_holder, default_notes, legal_footer, logo_data_uri)
     */
    public function __construct(
        private string $tenantId,
        private array $fields,
        private ?string $ibanSealed,
        private ?string $ibanLast4,
        private int $paymentTermsDays,
        private ?int $defaultWithholdingE4,
        private DateTimeImmutable $updatedAt,
        private ?string $updatedBy,
    ) {
    }

    /**
     * Replaces the data.
     *
     * @param array<string, string|null> $fields
     */
    public function change(array $fields, ?string $ibanSealed, ?string $ibanLast4, int $paymentTermsDays, ?int $defaultWithholdingE4, DateTimeImmutable $now, ?string $actor): void
    {
        $this->fields               = $fields;
        $this->ibanSealed           = $ibanSealed;
        $this->ibanLast4            = $ibanLast4;
        $this->paymentTermsDays     = $paymentTermsDays;
        $this->defaultWithholdingE4 = $defaultWithholdingE4;
        $this->updatedAt            = $now;
        $this->updatedBy            = $actor;
        ++$this->version;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /**
     * The plain fields.
     *
     * @return array<string, string|null>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /** The sealed IBAN. */
    public function getIbanSealed(): ?string
    {
        return $this->ibanSealed;
    }

    /** The IBAN's last four characters. */
    public function getIbanLast4(): ?string
    {
        return $this->ibanLast4;
    }

    /** Default payment terms in days. */
    public function getPaymentTermsDays(): int
    {
        return $this->paymentTermsDays;
    }

    /** Default withholding rate (e4; block B). */
    public function getDefaultWithholdingE4(): ?int
    {
        return $this->defaultWithholdingE4;
    }

    /** The version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /** The last change. */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** Who changed it last. */
    public function getUpdatedBy(): ?string
    {
        return $this->updatedBy;
    }
}
