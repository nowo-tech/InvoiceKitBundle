<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Ui;

use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;

use function gc_collect_cycles;
use function memory_get_usage;
use function substr;

/**
 * FrankenPHP worker mode with the kernel kept alive and NOT reset (REQ-RUNTIME-002): one kernel, the services resetter
 * never called, many requests alternating two tenants and two people. No page shows the other tenant's invoices or
 * the previous person's access, and memory stays flat.
 */
final class WorkerModeTest extends UiTestCase
{
    private const REQUESTS = 600;

    public function testAlternatingTenantsAndPeopleOnOneKernelNeverLeak(): void
    {
        $b = $this->ui();
        // Tenant "default": an issued invoice of Buyer SL; tenant "acme": a draft of Acme Buyer.
        $mine                          = $this->issued();
        $this->state($this->c)->tenant = 'acme';
        $theirs                        = $this->service($this->c, InvoiceDraftServiceInterface::class)->createBlank(new DraftInput(
            customer: new CustomerSnapshot('Acme Buyer', new PostalAddress('ES', 'Calle 2', null, '28002', 'Madrid'), new TaxId('B12345674', 'ES'), 'acme@example.com'),
            lines: [new DraftLineInput('Acme line', 10_000, 1_000, 210_000)],
        ));

        $baseline = 0;
        for ($i = 0; $i < self::REQUESTS; ++$i) {
            $acme                  = $i % 2 === 1;
            $state                 = $this->state($this->c);
            $state->tenant         = $acme ? 'acme' : 'default';
            $state->actor          = $acme ? 'bob' : 'alice';
            $state->grants['view'] = $i % 3 !== 2;
            $b->getHistory()->clear();
            $b->request('GET', '/invoices');
            if (!$state->grants['view']) {
                // A revoked permission is read per request, never remembered from the previous one.
                $this->assertResponseStatus(404);
                continue;
            }
            $this->assertResponseStatus(200);
            $html = (string) $b->getResponse()->getContent();
            self::assertStringContainsString($acme ? 'Acme Buyer' : 'Buyer SL', $html);
            self::assertStringNotContainsString('/invoices/' . ($acme ? $mine : $theirs), $html);
            self::assertStringNotContainsString($acme ? 'Buyer SL' : 'Acme Buyer', $html);
            if ($i === 99) {
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
        }
        gc_collect_cycles();
        self::assertLessThan(4 * 1024 * 1024, memory_get_usage() - $baseline, 'Memory grows across requests in one kernel.');
    }

    private function assertResponseStatus(int $status): void
    {
        self::assertSame($status, $this->browser->getResponse()->getStatusCode(), substr((string) $this->browser->getResponse()->getContent(), 0, 4000));
    }
}
