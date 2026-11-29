<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Input;

/**
 * The tenant's settings (retention years ≥ `retention.min_years`, the e-mail template).
 */
final readonly class SettingsInput
{
    /**
     * Wires the settings.
     */
    public function __construct(public int $retentionYears, public ?string $mailSubject = null, public ?string $mailBody = null)
    {
    }
}
