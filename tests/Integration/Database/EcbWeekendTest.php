<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;

/**
 * An `ecb` rate on a weekend: the port's latest published rate is Friday's; the issue on Saturday re-fetches once,
 * accepts the earlier date and freezes it (no loop).
 */
final class EcbWeekendTest extends InvoiceTestCase
{
    public function testSaturdayIssueFreezesTheLatestPublishedFridayRate(): void
    {
        $this->kit();
        $this->clock()->modify('2026-11-28 10:00:00');
        $this->issuer();
        $this->st()->latestPublished = true;
        $this->st()->rates['USD']    = new ExchangeRate(Currency::of('USD'), 1_084_200, new DateImmutable('2026-11-27'), 'ecb');
        $id                          = $this->draft(new DraftInput(customer: self::customer(), currency: 'USD', lines: [new DraftLineInput('A', 10_000, 10_000, 210_000)]));
        self::assertSame(1, $this->st()->rateCalls);

        $this->issue($id);

        $detail = $this->reader()->get($id);
        self::assertSame(Lifecycle::Issued, $detail->invoice->lifecycle);
        self::assertSame('2026-11-27', $detail->rate?->date->value);
        self::assertSame('ecb', $detail->rate->source);
        self::assertSame(2, $this->st()->rateCalls);
    }
}
