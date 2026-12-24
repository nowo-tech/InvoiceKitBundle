<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * How a rectifying invoice corrects its original (block B, FR-020): **by differences** (typed corrective lines,
 * negative amounts allowed) or **full** (the original's lines negated, not editable; the original ends `voided`).
 */
enum RectificationKind: string
{
    case Differences = 'differences';
    case Full        = 'full';

    /**
     * The VeriFactu `TipoRectificativa` of the record (block C request 2): `I` (by differences) for both kinds, because
     * a full rectifying invoice carries the original's lines negated, which is a difference equal to the whole
     * original; `S` (by substitution) would need the corrected amounts with the original's in `ImporteRectificacion`,
     * a kind v1 does not issue.
     *
     * @return 'I'
     */
    public function verifactuType(): string
    {
        return 'I';
    }
}
