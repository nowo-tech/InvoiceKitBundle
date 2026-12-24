<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Input;

use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;

/**
 * The tenant's settings (retention years ≥ `retention.min_years`, the e-mail template); block D2: the payment
 * reminders (null: kept as they are).
 */
final readonly class SettingsInput
{
    /**
     * Wires the settings.
     */
    public function __construct(public int $retentionYears, public ?string $mailSubject = null, public ?string $mailBody = null, public ?ReminderSettings $reminders = null)
    {
    }
}
