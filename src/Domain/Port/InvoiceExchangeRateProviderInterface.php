<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;

/**
 * Exchange rates per euro (Q-IK-12): the host's adapter (the ECB rate of the date, the previous business day when the
 * date has none). None by default (the rate is typed on the draft). The rate stays editable on the draft and is frozen
 * at issue.
 */
interface InvoiceExchangeRateProviderInterface
{
    /**
     * Units of the currency per euro on the date, or null when unknown.
     */
    public function perEur(Currency $currency, DateImmutable $on): ?ExchangeRate;
}
