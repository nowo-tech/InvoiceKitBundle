<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Ui;

use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Application\Input\RectificationInput;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\RectificationServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Enum\ViesStatus;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;

use function str_repeat;
use function strrpos;
use function substr;

/**
 * The block B pages (0.4.0): rectify (by differences and full), the rectifying draft's edit form, a new pro-forma, its
 * conversion and withdrawal, the VIES confirmation on the issue form, the withholding and recargo fields, the issuer's
 * default withholding, and the block B facts on the invoice page and the PDF document.
 */
final class BlockBPagesTest extends UiTestCase
{
    public function testRectifyPages(): void
    {
        $b  = $this->ui();
        $id = $this->issued();
        $b->request('GET', '/invoices/' . $id);
        self::assertStringContainsString('/invoices/' . $id . '/rectify', (string) $b->getResponse()->getContent());
        $crawler = $b->request('GET', '/invoices/' . $id . '/rectify');
        $this->assertStatus(200);
        $b->submit($crawler->filter('form[name="invoice_rectify"]')->form(['invoice_rectify[kind]' => 'differences', 'invoice_rectify[cause]' => 'R3', 'invoice_rectify[customer_notes]' => 'Bad debt']));
        $this->assertStatus(303);
        $edit = (string) $b->getResponse()->headers->get('Location');
        self::assertStringEndsWith('/edit', $edit);
        // The rectifying draft's form has no customer, currency nor tax choices; its lines are typed here.
        $crawler = $b->request('GET', $edit);
        $this->assertStatus(200);
        $html = (string) $b->getResponse()->getContent();
        self::assertStringNotContainsString('invoice_draft[customer_name]', $html);
        self::assertStringNotContainsString('invoice_draft[recargo]', $html);
        $b->submit($crawler->filter('form[name="invoice_draft"]')->form(['invoice_draft[lines][0][description]' => 'Correction', 'invoice_draft[lines][0][unit_price]' => '-10.00', 'invoice_draft[lines][0][tax_rate]' => '21']));
        $this->assertStatus(303);
        $show = (string) $b->getResponse()->headers->get('Location');
        $b->request('GET', $show);
        $html = (string) $b->getResponse()->getContent();
        self::assertStringContainsString('F2026-00001', $html);
        self::assertStringContainsString('R3', $html);
        self::assertStringContainsString('By differences', $html);
        $rectifying = substr($show, (int) strrpos($show, '/') + 1);
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($rectifying, $this->version($rectifying));
        $b->request('GET', '/invoices/' . $id);
        $html = (string) $b->getResponse()->getContent();
        self::assertStringContainsString('Partially rectified', $html);
        self::assertStringContainsString('R2026-00001', $html);
        // A rectifying invoice has no rectify action and its page refuses it.
        $b->request('GET', '/invoices/' . $rectifying);
        self::assertStringNotContainsString('/rectify', (string) $b->getResponse()->getContent());
        $b->request('GET', '/invoices/' . $rectifying . '/rectify');
        $this->assertStatus(409);

        // Full: the draft opens on its page, its edit form has no lines.
        $crawler = $b->request('GET', '/invoices/' . $id . '/rectify');
        $b->submit($crawler->filter('form[name="invoice_rectify"]')->form(['invoice_rectify[customer_notes]' => str_repeat('n', 5001)]));
        $this->assertStatus(422);
        // A full one of the partly rectified original is refused on the form; a fresh original takes it.
        $crawler = $b->request('GET', '/invoices/' . $id . '/rectify');
        $b->submit($crawler->filter('form[name="invoice_rectify"]')->form(['invoice_rectify[kind]' => 'full', 'invoice_rectify[cause]' => 'R1']));
        $this->assertStatus(422);
        self::assertStringContainsString('never rectified', (string) $b->getResponse()->getContent());
        $fresh = $this->draft();
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($fresh, $this->version($fresh));
        $crawler = $b->request('GET', '/invoices/' . $fresh . '/rectify');
        $b->submit($crawler->filter('form[name="invoice_rectify"]')->form(['invoice_rectify[kind]' => 'full', 'invoice_rectify[cause]' => 'R1']));
        $this->assertStatus(303);
        $full = (string) $b->getResponse()->headers->get('Location');
        self::assertStringEndsNotWith('/edit', $full);
        $fullId  = substr($full, (int) strrpos($full, '/') + 1);
        $crawler = $b->request('GET', '/invoices/' . $fullId . '/edit');
        self::assertStringNotContainsString('invoice_draft[lines]', (string) $b->getResponse()->getContent());
        $b->submit($crawler->filter('form[name="invoice_draft"]')->form(['invoice_draft[customer_notes]' => 'Cancelled']));
        $this->assertStatus(303);
        // A by-differences one issued meanwhile: the full one is refused at its issue form, under the original's lock.
        $fix = $this->service($this->c, RectificationServiceInterface::class)->createDraft(new InvoiceId($fresh), new RectificationInput(RectificationKind::Differences, RectificationCause::R4, null, [new DraftLineInput('Fix', 10_000, -100, 210_000)]))->id;
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($fix, $this->version($fix));
        $crawler = $b->request('GET', '/invoices/' . $fullId . '/issue');
        $b->submit($crawler->filter('form[name="invoice_issue"]')->form());
        $this->assertStatus(422);
        self::assertStringContainsString('never rectified', (string) $b->getResponse()->getContent());
        // The rectify page shows a refusal on the form (a draft refused on the original's state answers 409).
        $draft = $this->draft();
        $b->request('GET', '/invoices/' . $draft . '/rectify');
        $this->assertStatus(409);
        // Another invoice voided by a full rectifying invoice while its rectify form is open: 409 on the submit.
        $second = $this->draft();
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($second, $this->version($second));
        $crawler = $b->request('GET', '/invoices/' . $second . '/rectify');
        $form    = $crawler->filter('form[name="invoice_rectify"]')->form();
        $voiding = $this->service($this->c, RectificationServiceInterface::class)->createDraft(new InvoiceId($second), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($voiding->id, $this->version($voiding->id), new IssueOptions());
        $b->submit($form, ['invoice_rectify[kind]' => 'differences']);
        $this->assertStatus(409);
        $b->request('GET', '/invoices/' . $second);
        self::assertStringContainsString('Voided', (string) $b->getResponse()->getContent());
        $this->state($this->c)->grants['issue'] = false;
        $b->request('GET', '/invoices/' . $id . '/rectify');
        $this->assertStatus(404);
    }

    public function testProformaPages(): void
    {
        $b = $this->ui();
        $this->issuer();
        $b->request('GET', '/invoices');
        self::assertStringContainsString('/invoices/new?type=proforma', (string) $b->getResponse()->getContent());
        $crawler = $b->request('GET', '/invoices/new?type=proforma');
        $this->assertStatus(200);
        self::assertStringContainsString('New pro-forma', (string) $b->getResponse()->getContent());
        $b->submit($crawler->filter('form[name="invoice_draft"]')->form([
            'invoice_draft[customer_name]'          => 'Buyer SL',
            'invoice_draft[customer_country]'       => 'ES',
            'invoice_draft[customer_tax_id]'        => 'B12345674',
            'invoice_draft[customer_address_line1]' => 'Calle 1',
            'invoice_draft[customer_postal_code]'   => '28001',
            'invoice_draft[customer_city]'          => 'Madrid',
            'invoice_draft[withholding_rate]'       => '15',
            'invoice_draft[recargo]'                => '1',
            'invoice_draft[lines][0][description]'  => 'Estimate',
            'invoice_draft[lines][0][unit_price]'   => '100',
            'invoice_draft[lines][0][tax_rate]'     => '21',
            'invoice_draft[lines][0][withholding]'  => '1',
        ]));
        $this->assertStatus(303);
        $location = (string) $b->getResponse()->headers->get('Location');
        $id       = substr($location, (int) strrpos($location, '/') + 1);
        $detail   = $this->service($this->c, InvoiceReaderInterface::class)->get($id);
        self::assertSame(DocumentType::Proforma, $detail->invoice->type);
        self::assertSame(1_500, $detail->withholdingMinor);
        self::assertSame(520, $detail->surchargeMinor);
        $b->request('GET', $location);
        $html = (string) $b->getResponse()->getContent();
        self::assertStringContainsString('no fiscal value', $html);
        self::assertStringContainsString('Withholding (15 %)', $html);
        self::assertStringContainsString('5.2 %', $html);
        $crawler = $b->request('GET', '/invoices/' . $id . '/edit');
        self::assertSame('15', $crawler->filter('input[name="invoice_draft[withholding_rate]"]')->attr('value'));
        $b->submit($crawler->filter('form[name="invoice_draft"]')->form(['invoice_draft[withholding_rate]' => '200']));
        $this->assertStatus(422);
        $b->submit($crawler->filter('form[name="invoice_draft"]')->form(['invoice_draft[withholding_rate]' => 'abc']));
        $this->assertStatus(422);
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($id, $this->version($id));
        $crawler = $b->request('GET', '/invoices/' . $id);
        self::assertStringContainsString('P2026-00001', (string) $b->getResponse()->getContent());
        $token = (string) $crawler->filter('form[action*="/convert"] input[name="_token"]')->attr('value');
        $b->request('POST', '/invoices/' . $id . '/convert', ['_token' => $token]);
        $this->assertStatus(303);
        $converted = (string) $b->getResponse()->headers->get('Location');
        self::assertStringEndsWith('/edit', $converted);
        $b->request('GET', substr($converted, 0, -5));
        self::assertStringContainsString($id, (string) $b->getResponse()->getContent());
        $b->request('POST', '/invoices/' . $id . '/convert', ['_token' => $token]);
        $this->assertStatus(303);
        $b->followRedirect();
        self::assertStringContainsString('not possible in the invoice', (string) $b->getResponse()->getContent());
        $b->request('POST', '/invoices/' . $id . '/withdraw', ['_token' => $token]);
        $this->assertStatus(303);
        $b->followRedirect();
        self::assertStringContainsString('not possible in the invoice', (string) $b->getResponse()->getContent());

        $other = $this->service($this->c, InvoiceDraftServiceInterface::class)->createBlank(new DraftInput(customer: $detail->customer, lines: [new DraftLineInput('Estimate', 10_000, 100, 210_000)], type: DocumentType::Proforma));
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($other, $this->version($other));
        $b->request('POST', '/invoices/' . $other . '/withdraw', ['_token' => $token]);
        $this->assertStatus(303);
        self::assertSame(Lifecycle::Withdrawn, $this->service($this->c, InvoiceReaderInterface::class)->get($other)->invoice->lifecycle);
        $b->request('POST', '/invoices/' . $other . '/withdraw', ['_token' => 'bad']);
        $this->assertStatus(400);
        $b->request('POST', '/invoices/' . $other . '/convert', ['_token' => 'bad']);
        $this->assertStatus(400);
    }

    public function testViesConfirmationOnTheIssueForm(): void
    {
        $b = $this->ui();
        $this->issuer();
        $this->state($this->c)->vies = ViesStatus::Invalid;
        $id                          = $this->service($this->c, InvoiceDraftServiceInterface::class)->createBlank(new DraftInput(customer: new CustomerSnapshot('Acheteur SARL', new PostalAddress('FR', '1 rue', null, '75001', 'Paris'), new TaxId('FR40303265045', 'FR')), lines: [new DraftLineInput('Work', 10_000, 10_000, 210_000)]));
        $b->request('GET', '/invoices/' . $id);
        self::assertStringContainsString('not valid in VIES', (string) $b->getResponse()->getContent());
        $crawler = $b->request('GET', '/invoices/' . $id . '/issue');
        $b->submit($crawler->filter('form[name="invoice_issue"]')->form());
        $this->assertStatus(303);
        $b->followRedirect();
        self::assertStringContainsString('the VAT number was not valid in VIES', (string) $b->getResponse()->getContent());

        $other   = $this->service($this->c, InvoiceDraftServiceInterface::class)->createBlank(new DraftInput(customer: new CustomerSnapshot('Acheteur SARL', new PostalAddress('FR', '1 rue', null, '75001', 'Paris'), new TaxId('FR40303265045', 'FR')), lines: [new DraftLineInput('Work', 10_000, 10_000, 210_000)]));
        $crawler = $b->request('GET', '/invoices/' . $other . '/issue');
        $b->submit($crawler->filter('form[name="invoice_issue"]')->form(['invoice_issue[confirm_vies_failure]' => true]));
        $this->assertStatus(303);
        $b->followRedirect();
        $html = (string) $b->getResponse()->getContent();
        self::assertStringContainsString('reverse charge confirmed', $html);
        self::assertStringContainsString('Reverse charge', $html);
    }

    public function testIssuerDefaultWithholding(): void
    {
        $b       = $this->ui();
        $crawler = $b->request('GET', '/settings/invoicing');
        $form    = $crawler->filter('form[name="invoice_issuer"]')->form([
            'invoice_issuer[legal_name]'          => 'Seller SL',
            'invoice_issuer[tax_id]'              => 'A58818501',
            'invoice_issuer[country]'             => 'ES',
            'invoice_issuer[address_line1]'       => 'Gran Via 1',
            'invoice_issuer[postal_code]'         => '28013',
            'invoice_issuer[city]'                => 'Madrid',
            'invoice_issuer[default_withholding]' => '15',
        ]);
        $b->submit($form);
        $this->assertStatus(303);
        $crawler = $b->request('GET', '/settings/invoicing');
        self::assertSame('15', $crawler->filter('input[name="invoice_issuer[default_withholding]"]')->attr('value'));
        $b->submit($crawler->filter('form[name="invoice_issuer"]')->form(['invoice_issuer[default_withholding]' => 'abc']));
        $this->assertStatus(422);
    }

    private function assertStatus(int $status): void
    {
        self::assertSame($status, $this->browser->getResponse()->getStatusCode(), substr((string) $this->browser->getResponse()->getContent(), 0, 4000));
    }
}
