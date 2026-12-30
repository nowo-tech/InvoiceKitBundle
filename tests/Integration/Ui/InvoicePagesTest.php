<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Ui;

use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceLine;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;

use function str_repeat;
use function substr;

/**
 * The invoice pages end to end (contract §16): list and filters, new (blank and from a source), page, edit, preview,
 * issue, PDF, send, delete and internal notes, with their refusals.
 */
final class InvoicePagesTest extends UiTestCase
{
    public function testListAndFilters(): void
    {
        $b = $this->ui();
        $b->request('GET', '/invoices');
        $this->assertResponseStatus(200);
        self::assertStringContainsString('No invoices', (string) $b->getResponse()->getContent());
        $id = $this->issued();
        $this->draft();
        $b->request('GET', '/invoices?q=Buyer&type=invoice&lifecycle=issued&delivery=not_sent&payment=unpaid&series_key[]=default&from=2026-01-01&to=2099-12-31&currency=EUR&sort=number&direction=asc&per_page=10&page=1');
        $this->assertResponseStatus(200);
        self::assertStringContainsString('F2026-00001', (string) $b->getResponse()->getContent());
        $b->request('GET', '/invoices?q=' . str_repeat('x', 150) . '&page=99999');
        $this->assertResponseStatus(200);
        $b->request('GET', '/invoices?sort=nope&per_page=7');
        $this->assertResponseStatus(200);
        self::assertStringContainsString('/invoices/' . $id, (string) $b->getResponse()->getContent());

        $this->state($this->c)->grants['issue'] = false;
        $b->request('GET', '/invoices');
        $this->assertResponseStatus(200);
        self::assertStringNotContainsString('/invoices/new', (string) $b->getResponse()->getContent());
        $this->state($this->c)->grants['view'] = false;
        $b->request('GET', '/invoices');
        $this->assertResponseStatus(404);
    }

    public function testDenyStatus403(): void
    {
        $b                                             = $this->ui(['security' => ['deny_status' => 403]]);
        $this->state($this->c)->grants['amounts_view'] = false;
        $b->request('GET', '/invoices');
        $this->assertResponseStatus(403);
    }

    public function testFormPagesNeedTheIssuePermission(): void
    {
        $b                                      = $this->ui();
        $draft                                  = $this->draft();
        $id                                     = $this->issued();
        $this->state($this->c)->grants['issue'] = false;
        // A view-only person gets deny_status (404) on every form page, before any state check (no 409 that would
        // tell an issued invoice from a draft).
        foreach (['/invoices/new', '/invoices/new?source=crm.quote:Q-1', '/invoices/' . $draft . '/edit', '/invoices/' . $draft . '/issue', '/invoices/' . $id . '/edit', '/invoices/' . $id . '/send'] as $path) {
            $b->request('GET', $path);
            $this->assertResponseStatus(404);
        }
        // The POST actions too, before their token or form checks (no 400 / flash that would come first).
        foreach (['/invoices/' . $draft . '/delete?version=1', '/invoices/' . $id . '/internal-notes'] as $path) {
            $b->request('POST', $path);
            $this->assertResponseStatus(404);
        }
    }

    public function testNewBlank(): void
    {
        $b    = $this->ui();
        $form = $b->request('GET', '/invoices/new')->filter('form[name="invoice_draft"]')->form([
            'invoice_draft[customer_name]'              => 'New customer',
            'invoice_draft[customer_country]'           => 'es',
            'invoice_draft[customer_tax_id]'            => 'B12345674',
            'invoice_draft[customer_address_line1]'     => 'Street 2',
            'invoice_draft[customer_postal_code]'       => '08001',
            'invoice_draft[customer_city]'              => 'Barcelona',
            'invoice_draft[currency]'                   => 'usd',
            'invoice_draft[rate]'                       => '1.08',
            'invoice_draft[operation_date]'             => '2026-11-20',
            'invoice_draft[due_date]'                   => '2026-12-29',
            'invoice_draft[lines][0][description]'      => 'Work',
            'invoice_draft[lines][0][quantity]'         => '2.5',
            'invoice_draft[lines][0][unit_price]'       => '40.00',
            'invoice_draft[lines][0][tax_rate]'         => '21',
            'invoice_draft[lines][0][discount_amount]'  => '5',
            'invoice_draft[lines][1][description]'      => 'Course',
            'invoice_draft[lines][1][tax_category]'     => 'exempt',
            'invoice_draft[lines][1][exemption_code]'   => 'E1',
            'invoice_draft[lines][1][exemption_reason]' => 'Education',
            'invoice_draft[lines][1][unit_price]'       => '10',
            'invoice_draft[lines][1][discount_percent]' => '10',
            'invoice_draft[lines][1][supply_kind]'      => 'goods',
        ]);
        $b->submit($form);
        $this->assertResponseStatus(303);
        $b->followRedirect();
        $this->assertResponseStatus(200);
        $html = (string) $b->getResponse()->getContent();
        self::assertStringContainsString('New customer', $html);
        self::assertStringContainsString('USD / EUR', $html);
    }

    public function testNewBlankRefusals(): void
    {
        $b = $this->ui();
        foreach ([
            ['invoice_draft[currency]' => 'XXX'],
            ['invoice_draft[customer_name]' => 'X', 'invoice_draft[customer_country]' => 'bad', 'invoice_draft[rate]' => 'abc', 'invoice_draft[currency]' => 'USD', 'invoice_draft[due_date]' => '2026-02-31', 'invoice_draft[lines][0][description]' => 'Bad', 'invoice_draft[lines][0][quantity]' => 'x'],
            ['invoice_draft[lines][0][description]' => 'Exempt', 'invoice_draft[lines][0][tax_category]' => 'exempt'],
        ] as $values) {
            $form = $b->request('GET', '/invoices/new')->filter('form[name="invoice_draft"]')->form($values);
            $b->submit($form);
            $this->assertResponseStatus(422);
        }
        self::assertStringContainsString('Line 1', (string) $b->getResponse()->getContent());
    }

    public function testNewFromSource(): void
    {
        $b                                               = $this->ui();
        $ref                                             = new SourceRef('test.quote', 'q1');
        $this->state($this->c)->sources['test.quote:q1'] = new SourceDocument($ref, Currency::of('EUR'), 'Quote 1', [new SourceLine('Line', 10_000, 1_000, 210_000)], 1_210);
        $this->state($this->c)->sources['test.quote:q2'] = new SourceDocument(new SourceRef('test.quote', 'q2'), Currency::of('EUR'), 'Quote 2', [new SourceLine('Bad', 10_000, 1_000, 0, TaxCategory::Exempt)], 1_000);
        $b->request('GET', '/invoices/new?source=bad');
        $this->assertResponseStatus(303);
        $form = $b->request('GET', '/invoices/new?source=test.quote:q1')->filter('form[name="invoice_source"]')->form();
        $b->submit($form);
        $this->assertResponseStatus(303);
        self::assertStringContainsString('/edit', (string) $b->getResponse()->headers->get('Location'));
        $form = $b->request('GET', '/invoices/new?source=test.quote:q2')->filter('form[name="invoice_source"]')->form();
        $b->submit($form);
        $this->assertResponseStatus(422);
        $form = $b->request('GET', '/invoices/new?source=test.quote:missing')->filter('form[name="invoice_source"]')->form();
        $b->submit($form);
        $this->assertResponseStatus(404);
    }

    public function testShowVariants(): void
    {
        $b  = $this->ui();
        $id = $this->issued();
        $b->request('GET', '/invoices/' . $id);
        $this->assertResponseStatus(200);
        $html = (string) $b->getResponse()->getContent();
        self::assertStringContainsString('F2026-00001', $html);
        self::assertStringContainsString('/invoices/' . $id . '/pdf', $html);
        self::assertStringContainsString('/invoices/' . $id . '/send', $html);
        self::assertStringContainsString('Consulting &lt;b&gt;', $html);

        $empty = $this->service($this->c, InvoiceDraftServiceInterface::class)->createBlank(new DraftInput());
        $b->request('GET', '/invoices/' . $empty);
        $this->assertResponseStatus(200);
        self::assertStringContainsString('No lines yet', (string) $b->getResponse()->getContent());
        $noStreet = $this->service($this->c, InvoiceDraftServiceInterface::class)->createBlank(new DraftInput(new CustomerSnapshot('Consumer', new PostalAddress('FR'))));
        $b->request('GET', '/invoices/' . $noStreet);
        $this->assertResponseStatus(200);

        $this->state($this->c)->grants['issue'] = false;
        $b->request('GET', '/invoices/' . $id);
        $this->assertResponseStatus(200);
        self::assertStringContainsString('/invoices/' . $id . '/pdf', (string) $b->getResponse()->getContent());
        $b->request('GET', '/invoices/' . $empty);
        $this->assertResponseStatus(200);
        self::assertStringNotContainsString('/edit', (string) $b->getResponse()->getContent());
        $b->request('GET', '/invoices/00000000-0000-7000-8000-000000000000');
        $this->assertResponseStatus(404);
    }

    public function testEdit(): void
    {
        $b       = $this->ui();
        $id      = $this->draft();
        $crawler = $b->request('GET', '/invoices/' . $id . '/edit');
        $this->assertResponseStatus(200);
        $b->submit($crawler->filter('form[name="invoice_draft"]')->form(['invoice_draft[payment_terms]' => 'Now']));
        $this->assertResponseStatus(303);
        $b->submit($crawler->filter('form[name="invoice_draft"]')->form(['invoice_draft[payment_terms]' => 'Stale']));
        $this->assertResponseStatus(422);
        self::assertStringContainsString('changed this invoice meanwhile', (string) $b->getResponse()->getContent());
        $this->issuer();
        $crawler = $b->request('GET', '/invoices/' . $id . '/edit');
        $b->submit($crawler->filter('form[name="invoice_draft"]')->form(['invoice_draft[lines][0][tax_rate]' => '7']));
        $this->assertResponseStatus(422);

        $issued = $this->draft();
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($issued, $this->version($issued));
        $b->request('GET', '/invoices/' . $issued . '/edit');
        $this->assertResponseStatus(409);
    }

    public function testPreviewAndPdf(): void
    {
        $b  = $this->ui();
        $id = $this->draft();
        $b->request('GET', '/invoices/' . $id . '/preview.pdf');
        $this->assertResponseStatus(200);
        self::assertSame('application/pdf', $b->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('inline', (string) $b->getResponse()->headers->get('Content-Disposition'));
        $issued = $this->issued();
        $b->request('GET', '/invoices/' . $issued . '/pdf');
        $this->assertResponseStatus(200);
        self::assertSame('attachment; filename="F2026-00001.pdf"', $b->getResponse()->headers->get('Content-Disposition'));
        self::assertSame('nosniff', $b->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', (string) $b->getResponse()->headers->get('Cache-Control'));
    }

    public function testIssue(): void
    {
        $b       = $this->ui();
        $id      = $this->draft();
        $crawler = $b->request('GET', '/invoices/' . $id . '/issue');
        $this->assertResponseStatus(200);
        $b->submit($crawler->filter('form[name="invoice_issue"]')->form());
        $this->assertResponseStatus(422);
        self::assertStringContainsString('Complete the issuer data first', (string) $b->getResponse()->getContent());
        $this->issuer();
        $b->submit($crawler->filter('form[name="invoice_issue"]')->form(['invoice_issue[version]' => '999']));
        $this->assertResponseStatus(422);
        $crawler = $b->request('GET', '/invoices/' . $id . '/issue');
        $b->submit($crawler->filter('form[name="invoice_issue"]')->form(['invoice_issue[confirm_over_invoicing]' => true]));
        $this->assertResponseStatus(303);
        $b->followRedirect();
        self::assertStringContainsString('issued', (string) $b->getResponse()->getContent());
        $b->request('GET', '/invoices/' . $id . '/issue');
        $this->assertResponseStatus(409);

        $this->state($this->c)->failRender = true;
        $other                             = $this->draft();
        $crawler                           = $b->request('GET', '/invoices/' . $other . '/issue');
        $b->submit($crawler->filter('form[name="invoice_issue"]')->form());
        $this->assertResponseStatus(303);
        $b->followRedirect();
        self::assertStringContainsString('will be stored shortly', (string) $b->getResponse()->getContent());
    }

    public function testSend(): void
    {
        $b     = $this->ui();
        $draft = $this->draft();
        $b->request('GET', '/invoices/' . $draft . '/send');
        $this->assertResponseStatus(409);
        $id      = $this->issued();
        $crawler = $b->request('GET', '/invoices/' . $id . '/send');
        $this->assertResponseStatus(200);
        $b->submit($crawler->filter('form[name="invoice_send"]')->form(['invoice_send[recipients]' => 'not-an-email']));
        $this->assertResponseStatus(422);
        $this->state($this->c)->failMail = true;
        $b->submit($crawler->filter('form[name="invoice_send"]')->form(['invoice_send[recipients]' => 'a@example.com']));
        $this->assertResponseStatus(422);
        self::assertStringContainsString('Sending is not available', (string) $b->getResponse()->getContent());
        $this->state($this->c)->failMail = false;
        $b->submit($crawler->filter('form[name="invoice_send"]')->form(['invoice_send[recipients]' => 'a@example.com, b@example.com', 'invoice_send[subject]' => 'Hi', 'invoice_send[body]' => 'Body']));
        $this->assertResponseStatus(303);
        self::assertCount(1, $this->state($this->c)->mails);

        $this->state($this->c)->failRender = true;
        $pending                           = $this->draft();
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($pending, $this->version($pending));
        $crawler = $b->request('GET', '/invoices/' . $pending . '/send');
        $b->submit($crawler->filter('form[name="invoice_send"]')->form(['invoice_send[recipients]' => 'a@example.com']));
        $this->assertResponseStatus(422);
        self::assertStringContainsString('not ready yet', (string) $b->getResponse()->getContent());
    }

    public function testDeleteAndNotes(): void
    {
        $b  = $this->ui();
        $id = $this->draft();
        $b->request('POST', '/invoices/' . $id . '/delete?version=1', ['_token' => 'bad']);
        $this->assertResponseStatus(400);
        $b->request('POST', '/invoices/' . $id . '/delete?version=999', ['_token' => $this->token($id)]);
        $this->assertResponseStatus(303);
        self::assertStringContainsString('/invoices/' . $id, (string) $b->getResponse()->headers->get('Location'));

        $crawler = $b->request('GET', '/invoices/' . $id);
        $notes   = $crawler->filter('form[name="invoice_notes"]')->form();
        $b->submit($notes, ['invoice_notes[internal_notes]' => 'Call first']);
        $this->assertResponseStatus(303);
        $b->submit($notes, ['invoice_notes[internal_notes]' => 'Stale']);
        $this->assertResponseStatus(303);
        $crawler = $b->request('GET', '/invoices/' . $id);
        $b->submit($crawler->filter('form[name="invoice_notes"]')->form(), ['invoice_notes[internal_notes]' => str_repeat('a', 10001)]);
        $this->assertResponseStatus(303);
        $b->request('POST', '/invoices/' . $id . '/internal-notes', ['invoice_notes' => ['internal_notes' => 'x']]);
        $this->assertResponseStatus(303);
        $b->followRedirect();
        self::assertStringContainsString('could not be saved', (string) $b->getResponse()->getContent());

        $b->request('POST', '/invoices/' . $id . '/delete?version=' . $this->version($id), ['_token' => $this->token($id)]);
        $this->assertResponseStatus(303);
        self::assertStringEndsWith('/invoices', (string) $b->getResponse()->headers->get('Location'));
    }

    private function token(string $id): string
    {
        $crawler = $this->browser->request('GET', '/invoices/' . $id);

        return (string) $crawler->filter('form[action*="/delete"] input[name="_token"]')->attr('value');
    }

    private function assertResponseStatus(int $status): void
    {
        self::assertSame($status, $this->browser->getResponse()->getStatusCode(), substr((string) $this->browser->getResponse()->getContent(), 0, 4000));
    }
}
