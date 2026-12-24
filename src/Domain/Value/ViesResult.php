<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\ViesStatus;

/**
 * The answer of the host's VIES checker (block B, FR-023): the status, the consultation id of a valid answer (the
 * evidence the reverse charge rests on, at most 64 characters on one line) and when it was checked. Stored on the
 * invoice (status, consultation id, instant), never the VAT number in the audit.
 */
final readonly class ViesResult
{
    /**
     * @throws InvalidArgumentException a consultation id out of its rule
     */
    public function __construct(public ViesStatus $status, public ?string $consultationId, public DateTimeImmutable $checkedAt)
    {
        Text::optionalLine($consultationId, 64, 'A VIES consultation id');
    }

    /**
     * The answer of a checker that cannot answer (none configured, or it failed).
     */
    public static function unavailable(DateTimeImmutable $at): self
    {
        return new self(ViesStatus::Unavailable, null, $at);
    }

    /**
     * Whether the VAT number is valid.
     */
    public function isValid(): bool
    {
        return $this->status === ViesStatus::Valid;
    }
}
