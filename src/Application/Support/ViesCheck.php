<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceViesCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxRuleResolver;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\ViesResult;
use Throwable;

use function str_starts_with;
use function substr;

/**
 * The VIES check of a draft's customer (block B, FR-023), always outside a write unit and its locks: only for a
 * business customer with a tax id in another member state inside the EU VAT area; the number is the tax id's
 * comparison key without its country prefix, and the country is the VIES member-state code (`EL` for Greece, else
 * the ISO code). No checker, or a checker that throws: `unavailable`.
 * Stateless.
 *
 * @internal
 */
final class ViesCheck
{
    /**
     * The answer for the customer, or null when no check applies.
     */
    public static function run(?InvoiceViesCheckerInterface $checker, ?string $issuerCountry, ?CustomerSnapshot $customer, DateTimeImmutable $now): ?ViesResult
    {
        if (!$customer instanceof CustomerSnapshot || !$customer->taxId instanceof TaxId || !TaxRuleResolver::needsVies($issuerCountry, $customer->address, $customer->kind === CustomerKind::Business, true)) {
            return null;
        }
        $country = $customer->address->country;
        $number  = $customer->taxId->key;
        if (str_starts_with($number, $country) || ($country === 'GR' && str_starts_with($number, 'EL'))) {
            $number = substr($number, 2);
        }
        if (!$checker instanceof InvoiceViesCheckerInterface) {
            return ViesResult::unavailable($now);
        }
        try {
            return $checker->check($country === 'GR' ? 'EL' : $country, $number);
        } catch (Throwable) {
            return ViesResult::unavailable($now);
        }
    }
}
