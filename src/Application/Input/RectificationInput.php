<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Input;

use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;

/**
 * A rectifying draft (block B, FR-020): the kind, the cause, the series (null: the tenant's default rectifying series),
 * the corrective lines of a rectifying invoice by differences (negative amounts allowed; null or empty: none yet, added
 * by editing the draft; refused on a full one, whose lines are the original's negated), and the notes printed for the
 * customer (null: none).
 */
final readonly class RectificationInput
{
    /**
     * @param list<DraftLineInput>|null $lines
     */
    public function __construct(
        public RectificationKind $kind,
        public RectificationCause $cause,
        public ?string $seriesKey = null,
        public ?array $lines = null,
        public ?string $customerNotes = null,
    ) {
    }
}
