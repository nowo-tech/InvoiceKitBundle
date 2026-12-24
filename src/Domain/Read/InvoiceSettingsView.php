<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;

/**
 * The settings page (contract §6): the settings and their version, and the issuer (its masked IBAN, its version, its
 * missing fields) and whether the kit stores it (`kit`) or a host provider gives it (`provider`, read-only here); block
 * D2: the payment reminders.
 */
final readonly class InvoiceSettingsView
{
    /**
     * @param list<string> $missing missing issuer fields
     */
    public function __construct(
        public int $retentionYears,
        public ?string $mailSubject,
        public ?string $mailBody,
        public int $version,
        public ?IssuerProfile $issuer,
        public ?string $ibanMasked,
        public int $issuerVersion,
        public bool $issuerEditable,
        public array $missing,
        public ReminderSettings $reminders = new ReminderSettings(),
    ) {
    }
}
