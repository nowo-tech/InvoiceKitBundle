<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Ui;

use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoicePaymentServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestPayLinks;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\Host;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function preg_match;
use function substr;

/**
 * The block D pages: the payments section, paid / outstanding and the Pay link on the invoice page, the record (payment
 * or refund), mark-as-paid and void forms with their refusals, the double submit answered by the first payment, the
 * state and permission refusals, and the reminder fields of the settings page.
 */
final class PaymentPagesTest extends UiTestCase
{
    public function testRecordMarkPaidRefundAndVoid(): void
    {
        $b  = $this->ui();
        $id = $this->issued();
        $b->request('GET', '/invoices/' . $id);
        $html = (string) $b->getResponse()->getContent();
        self::assertStringContainsString('No payments recorded.', $html);
        self::assertStringContainsString('/invoices/' . $id . '/payments/new', $html);
        self::assertStringContainsString('/invoices/' . $id . '/mark-paid', $html);
        self::assertStringContainsString('Outstanding', $html);
        $total = $this->service($this->c, InvoiceReaderInterface::class)->get($id)->invoice->totalMinor;

        $crawler = $b->request('GET', '/invoices/' . $id . '/payments/new');
        $this->assertStatus(200);
        // Payment only (nothing paid yet: no refund).
        self::assertStringNotContainsString('value="refund"', (string) $b->getResponse()->getContent());
        $form = $crawler->filter('form[name="invoice_payment"]')->form(['invoice_payment[amount]' => 'abc']);
        $b->submit($form);
        $this->assertStatus(422);
        self::assertStringContainsString('Type an amount other than zero.', (string) $b->getResponse()->getContent());
        $b->submit($crawler->filter('form[name="invoice_payment"]')->form(['invoice_payment[amount]' => '99999.00']));
        $this->assertStatus(422);
        self::assertStringContainsString('The payment is more than the amount outstanding.', (string) $b->getResponse()->getContent());
        $b->submit($crawler->filter('form[name="invoice_payment"]')->form(['invoice_payment[amount]' => '10', 'invoice_payment[paid_on]' => 'not a date']));
        $this->assertStatus(422);
        $b->submit($crawler->filter('form[name="invoice_payment"]')->form(['invoice_payment[amount]' => '10', 'invoice_payment[reference]' => '4111 1111 1111 1111']));
        $this->assertStatus(422);
        self::assertStringContainsString('Never type a card number', (string) $b->getResponse()->getContent());
        // A key this page did not make is refused (keys of other origins or payments are never reachable from the form).
        $b->submit($crawler->filter('form[name="invoice_payment"]')->form(['invoice_payment[amount]' => '10', 'invoice_payment[idempotency_key]' => 'evt_1']));
        $this->assertStatus(422);
        $ok = $crawler->filter('form[name="invoice_payment"]')->form(['invoice_payment[amount]' => '10.00', 'invoice_payment[reference]' => 'TRF <42>']);
        $b->submit($ok);
        $this->assertStatus(303);
        $b->followRedirect();
        $html = (string) $b->getResponse()->getContent();
        self::assertStringContainsString('Payment recorded.', $html);
        self::assertStringContainsString('TRF &lt;42&gt;', $html);
        self::assertSame(1, preg_match('#/invoices/' . $id . '/payments/([0-9a-f-]{36})/void#', $html, $m));
        // The same form again (a double submit): the first payment answers, nothing new.
        $b->submit($ok);
        $this->assertStatus(303);
        $b->followRedirect();
        self::assertStringContainsString('This payment was already recorded.', (string) $b->getResponse()->getContent());
        self::assertCount(1, $this->service($this->c, InvoicePaymentServiceInterface::class)->list(new InvoiceId($id)));

        // Mark as paid, then nothing outstanding: the page is refused, a refund is offered.
        $crawler = $b->request('GET', '/invoices/' . $id . '/mark-paid');
        $this->assertStatus(200);
        $b->submit($crawler->filter('form[name="invoice_mark_paid"]')->form(['invoice_mark_paid[reference]' => "a\u{2028}b"]));
        $this->assertStatus(422);
        $b->submit($crawler->filter('form[name="invoice_mark_paid"]')->form());
        $this->assertStatus(303);
        self::assertSame(PaymentStatus::Paid, $this->service($this->c, InvoiceReaderInterface::class)->get($id)->invoice->payment);
        $b->request('GET', '/invoices/' . $id . '/mark-paid');
        $this->assertStatus(409);
        $crawler = $b->request('GET', '/invoices/' . $id . '/payments/new');
        $this->assertStatus(200);
        self::assertStringNotContainsString('value="payment"', (string) $b->getResponse()->getContent());
        $b->submit($crawler->filter('form[name="invoice_payment"]')->form(['invoice_payment[kind]' => 'refund', 'invoice_payment[amount]' => '5.00']));
        $this->assertStatus(303);
        self::assertSame(500, $this->service($this->c, InvoiceReaderInterface::class)->get($id)->invoice->outstandingMinor);
        self::assertGreaterThan(500, $total);

        // Void: the confirmation is needed; a stale form is refused; the voided row stays listed.
        $void    = '/invoices/' . $id . '/payments/' . $m[1] . '/void';
        $crawler = $b->request('GET', $void);
        $this->assertStatus(200);
        self::assertStringContainsString('10.00 EUR', (string) $b->getResponse()->getContent());
        $b->submit($crawler->filter('form[name="invoice_payment_void"]')->form());
        $this->assertStatus(422);
        $b->submit($crawler->filter('form[name="invoice_payment_void"]')->form(['invoice_payment_void[confirm]' => '1', 'invoice_payment_void[version]' => '1']));
        $this->assertStatus(422);
        self::assertStringContainsString('reload it and try again', (string) $b->getResponse()->getContent());
        $crawler = $b->request('GET', $void);
        $b->submit($crawler->filter('form[name="invoice_payment_void"]')->form(['invoice_payment_void[confirm]' => '1']));
        $this->assertStatus(303);
        $b->followRedirect();
        $html = (string) $b->getResponse()->getContent();
        self::assertStringContainsString('Payment voided.', $html);
        self::assertStringContainsString('Voided', $html);
        $b->request('GET', $void);
        $this->assertStatus(404);
    }

    public function testRefusalsStatesAndPermissions(): void
    {
        $b = $this->ui();
        $this->issuer();
        $draft = $this->draft();
        $b->request('GET', '/invoices/' . $draft);
        self::assertStringNotContainsString('invoice-payments', (string) $b->getResponse()->getContent());
        $b->request('GET', '/invoices/' . $draft . '/payments/new');
        $this->assertStatus(409);
        $b->request('GET', '/invoices/' . $draft . '/mark-paid');
        $this->assertStatus(409);
        $id = $this->draft();
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($id, $this->version($id));
        // A stale page: the record and mark-paid forms show the conflict.
        $crawler = $b->request('GET', '/invoices/' . $id . '/payments/new');
        $b->submit($crawler->filter('form[name="invoice_payment"]')->form(['invoice_payment[amount]' => '1', 'invoice_payment[version]' => '0']));
        $this->assertStatus(422);
        $crawler = $b->request('GET', '/invoices/' . $id . '/mark-paid');
        $b->submit($crawler->filter('form[name="invoice_mark_paid"]')->form(['invoice_mark_paid[version]' => 'x']));
        $this->assertStatus(422);
        // Without issue: no payment actions, no void links, the pages refused.
        $this->state($this->c)->grants['issue'] = false;
        $b->request('GET', '/invoices/' . $id);
        $html = (string) $b->getResponse()->getContent();
        self::assertStringNotContainsString('/payments/new', $html);
        self::assertStringContainsString('invoice-payments', $html);
        $b->request('GET', '/invoices/' . $id . '/payments/new');
        self::assertSame(404, $b->getResponse()->getStatusCode());
        $b->request('GET', '/invoices/' . $id . '/payments/0193a0b4-1111-7aaa-8bbb-123456789abc/void');
        self::assertSame(404, $b->getResponse()->getStatusCode());
    }

    public function testPayLinkAndReminderSettings(): void
    {
        $this->c = $this->boot(['ui' => ['enabled' => true], 'payments' => ['link_provider' => 'test.pay_links']], static function (ContainerConfigurator $container, string $url): void {
            Host::standard()($container, $url);
            $container->services()->set('test.pay_links', TestPayLinks::class)->public();
        }, ['nowo_invoice_kit_ui', 'nowo_invoice_kit_settings_ui']);
        $b = $this->c->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $b);
        $b->disableReboot();
        $this->browser = $b;
        $id            = $this->issued();
        $b->request('GET', '/invoices/' . $id);
        self::assertStringContainsString('https://pay.example.com/' . $id . '/', (string) $b->getResponse()->getContent());
        $crawler = $b->request('GET', '/settings/invoicing');
        $this->assertStatus(200);
        $b->submit($crawler->filter('form[name="invoice_settings"]')->form(['invoice_settings[reminder_max]' => '13']));
        $this->assertStatus(422);
        self::assertStringContainsString('Reminders in total: 1 to 12.', (string) $b->getResponse()->getContent());
        $b->submit($crawler->filter('form[name="invoice_settings"]')->form(['invoice_settings[reminders_enabled]' => '1', 'invoice_settings[reminder_days_before]' => '2', 'invoice_settings[reminder_every_days]' => '5', 'invoice_settings[reminder_max]' => '4', 'invoice_settings[reminder_subject]' => 'Owed {number}', 'invoice_settings[reminder_body]' => 'Pay {pay_link}']));
        $this->assertStatus(303);
        $rules = $this->service($this->c, InvoiceSettingsServiceInterface::class)->get()->reminders;
        self::assertSame([true, 2, 5, 4, 'Owed {number}', 'Pay {pay_link}'], [$rules->enabled, $rules->daysBefore, $rules->everyDays, $rules->maxCount, $rules->subject, $rules->body]);
    }

    private function assertStatus(int $status): void
    {
        self::assertSame($status, $this->browser->getResponse()->getStatusCode(), substr((string) $this->browser->getResponse()->getContent(), 0, 4000));
    }
}
