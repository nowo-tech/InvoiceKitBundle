<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Read;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Read\CustomerInvoiceSummary;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocument;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceFilter;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Read\SourceLedgerView;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use PHPUnit\Framework\TestCase;

use function array_fill;
use function str_repeat;

final class ReadModelsTest extends TestCase
{
    public function testSummaryLedgerDocument(): void
    {
        $summary = new CustomerInvoiceSummary(new CustomerRef('crm.company', '1'), 2, ['issued' => 2], ['unpaid' => 2], 1, 0, null);
        self::assertNull($summary->amounts);
        $ledger = new SourceLedgerView(new SourceRef('crm.quote', '1'), 'EUR', 1000, 250, 100, []);
        self::assertSame(750, $ledger->remainingMinor());
        self::assertSame(25, $ledger->percent());
        self::assertSame(0, (new SourceLedgerView(new SourceRef('crm.quote', '1'), 'EUR', 0, 250, 0, []))->percent());
        $document = new InvoiceDocument('i', DocumentType::Invoice, null, 'L', null, null, null, 'EUR', 'en', new IssuerProfile(null, null, null), new CustomerSnapshot('B', new PostalAddress('ES')), [], [], '0', '0', '0', null, '0', null, null, null, null, null, [], null);
        self::assertTrue($document->isDraft());
    }

    public function testFilterAndQueryRules(): void
    {
        self::assertSame(['a', 'b-2'], (new InvoiceFilter(seriesKeys: ['a', 'b-2']))->seriesKeys);
        self::assertSame(2, (new InvoiceListQuery(sort: 'total', direction: 'asc', page: 2, perPage: 10))->page);
        foreach ([
            static fn (): InvoiceFilter => new InvoiceFilter(seriesKeys: array_fill(0, 51, 'a')),
            static fn (): InvoiceFilter => new InvoiceFilter(seriesKeys: ['Bad']),
            static fn (): InvoiceFilter => new InvoiceFilter(text: str_repeat('a', 101)),
            static fn (): InvoiceListQuery => new InvoiceListQuery(sort: 'x'),
            static fn (): InvoiceListQuery => new InvoiceListQuery(direction: 'up'),
            static fn (): InvoiceListQuery => new InvoiceListQuery(page: 0),
            static fn (): InvoiceListQuery => new InvoiceListQuery(perPage: 7),
        ] as $make) {
            try {
                $make();
                self::fail('Expected a refusal.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
