<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

/**
 * The level of an API grant (contract §15): `view` ⊂ `issue` ⊂ `manage`.
 */
enum InvoiceApiLevel: string
{
    case View   = 'view';
    case Issue  = 'issue';
    case Manage = 'manage';

    /**
     * Whether this level includes `$required`.
     */
    public function includes(self $required): bool
    {
        $rank = static fn (self $level): int => match ($level) {
            self::View   => 1,
            self::Issue  => 2,
            self::Manage => 3,
        };

        return $rank($this) >= $rank($required);
    }
}
