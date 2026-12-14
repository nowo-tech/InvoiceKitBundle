<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Ui;

use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Application\Input\SettingsInput;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\KitIssuerProvider;

use function json_encode;
use function substr;

/**
 * The settings page (contract §16): issuer (kit storage) and retention / e-mail template, their refusals, the
 * provider mode and the switched-off settings loader. Since 0.3.0 the settings need `manage` alone: a manage-only
 * person (no `amounts_view`) reads and saves them and sees no amount; without `manage` the answer stays 404.
 */
final class SettingsPageTest extends UiTestCase
{
    public function testIssuerAndSettings(): void
    {
        $b       = $this->ui();
        $crawler = $b->request('GET', '/settings/invoicing');
        $this->expectStatus(200);
        self::assertStringContainsString('Legal name', (string) $b->getResponse()->getContent());
        $issuer = [
            'invoice_issuer[legal_name]'    => 'Seller SL',
            'invoice_issuer[tax_id]'        => 'A58818501',
            'invoice_issuer[country]'       => 'es',
            'invoice_issuer[address_line1]' => 'Gran Via 1',
            'invoice_issuer[postal_code]'   => '28013',
            'invoice_issuer[city]'          => 'Madrid',
            'invoice_issuer[iban]'          => 'ES91 2100 0418 4502 0005 1332',
        ];
        $b->submit($crawler->filter('form[name="invoice_issuer"]')->form(['invoice_issuer[iban]' => 'ES00 bad'] + $issuer));
        $this->expectStatus(422);
        $b->submit($crawler->filter('form[name="invoice_issuer"]')->form(['invoice_issuer[tax_id]' => 'A58818500'] + $issuer));
        $this->expectStatus(422);
        $b->submit($crawler->filter('form[name="invoice_issuer"]')->form($issuer));
        $this->expectStatus(303);
        $b->submit($crawler->filter('form[name="invoice_issuer"]')->form($issuer));
        $this->expectStatus(422);
        $crawler = $b->request('GET', '/settings/invoicing');
        self::assertStringContainsString('ES** ', (string) $b->getResponse()->getContent());
        self::assertStringContainsString('ready to issue', (string) $b->getResponse()->getContent());
        $b->submit($crawler->filter('form[name="invoice_issuer"]')->form(['invoice_issuer[iban]' => ''] + $issuer));
        $this->expectStatus(303);

        $crawler = $b->request('GET', '/settings/invoicing');
        $b->submit($crawler->filter('form[name="invoice_settings"]')->form(['invoice_settings[retention_years]' => '2']));
        $this->expectStatus(422);
        $b->submit($crawler->filter('form[name="invoice_settings"]')->form(['invoice_settings[retention_years]' => '7', 'invoice_settings[mail_subject]' => 'Invoice {number}', 'invoice_settings[mail_body]' => 'Hello']));
        $this->expectStatus(303);
        $b->submit($crawler->filter('form[name="invoice_settings"]')->form(['invoice_settings[retention_years]' => '8']));
        $this->expectStatus(422);
        $b->submit($crawler->filter('form[name="invoice_settings"]')->form(['invoice_settings[retention_years]' => 'x']));
        $this->expectStatus(422);
    }

    public function testIssuerSaveKeepsTheLogoAndTheWithholdingSetThroughTheService(): void
    {
        $b        = $this->ui();
        $logo     = 'data:image/png;base64,iVBORw0KGgo=';
        $settings = $this->service($this->c, InvoiceSettingsServiceInterface::class);
        $settings->updateIssuer(new IssuerInput(new IssuerProfile('Seller SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 1', null, '28013', 'Madrid'), defaultWithholding: new Percent(150_000), logoDataUri: $logo), false), 0);

        $crawler = $b->request('GET', '/settings/invoicing');
        $this->expectStatus(200);
        $b->submit($crawler->filter('form[name="invoice_issuer"]')->form(['invoice_issuer[legal_name]' => 'Seller Two SL']));
        $this->expectStatus(303);

        $issuer = $settings->get()->issuer;
        self::assertSame('Seller Two SL', $issuer?->legalName);
        self::assertSame(150_000, $issuer->defaultWithholding?->e4);
        self::assertSame($logo, $issuer->logoDataUri);
    }

    public function testManageAloneReadsAndSavesTheSettingsWithoutAnyAmount(): void
    {
        $b       = $this->ui();
        $id      = $this->issued();
        $invoice = $this->service($this->c, InvoiceReaderInterface::class)->get($id)->invoice;
        $amounts = [];
        foreach ([$invoice->totalMinor, $invoice->netMinor, $invoice->taxMinor] as $minor) {
            $amounts[] = Money::format($minor, $invoice->exponent);
        }
        $this->state($this->c)->grants = ['view' => false, 'issue' => false, 'manage' => true, 'amounts_view' => false];

        $crawler = $b->request('GET', '/settings/invoicing');
        $this->expectStatus(200);
        $this->assertNoAmount((string) $b->getResponse()->getContent(), $amounts);
        $b->submit($crawler->filter('form[name="invoice_settings"]')->form(['invoice_settings[retention_years]' => '7', 'invoice_settings[mail_subject]' => 'Invoice {number}', 'invoice_settings[mail_body]' => 'Total {total}']));
        $this->expectStatus(303);
        $b->followRedirect();
        $this->expectStatus(200);
        $this->assertNoAmount((string) $b->getResponse()->getContent(), $amounts);
        $crawler = $b->getCrawler();
        $b->submit($crawler->filter('form[name="invoice_issuer"]')->form(['invoice_issuer[legal_name]' => 'Seller Two SL', 'invoice_issuer[tax_id]' => 'A58818501', 'invoice_issuer[country]' => 'ES', 'invoice_issuer[address_line1]' => 'Gran Via 2', 'invoice_issuer[postal_code]' => '28013', 'invoice_issuer[city]' => 'Madrid']));
        $this->expectStatus(303);
        $b->followRedirect();
        $this->expectStatus(200);
        $body = (string) $b->getResponse()->getContent();
        self::assertStringContainsString('Seller Two SL', $body);
        $this->assertNoAmount($body, $amounts);

        $settings = $this->service($this->c, InvoiceSettingsServiceInterface::class);
        $view     = $settings->get();
        $this->assertNoAmount((string) json_encode($view), $amounts);
        self::assertGreaterThan($view->version, $settings->update(new SettingsInput(9), $view->version));
        self::assertGreaterThan($view->issuerVersion, $settings->updateIssuer(new IssuerInput(new IssuerProfile('Seller Three SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 3', null, '28013', 'Madrid')), true), $view->issuerVersion));
        self::assertSame(9, $settings->get()->retentionYears);
    }

    public function testWithoutManageTheSettingsStayHidden(): void
    {
        $b                             = $this->ui();
        $this->state($this->c)->grants = ['view' => true, 'issue' => true, 'manage' => false, 'amounts_view' => true];
        $b->request('GET', '/settings/invoicing');
        $this->expectStatus(404);
        $settings = $this->service($this->c, InvoiceSettingsServiceInterface::class);
        foreach ([static fn () => $settings->get(), static fn () => $settings->update(new SettingsInput(7), 0), static fn () => $settings->updateIssuer(new IssuerInput(new IssuerProfile('Seller SL', null, null), false), 0)] as $call) {
            try {
                $call();
                self::fail('manage is required');
            } catch (AccessDeniedException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testProviderMode(): void
    {
        $b = $this->ui(['issuer' => ['storage' => 'provider', 'provider' => KitIssuerProvider::class]]);
        $b->request('GET', '/settings/invoicing');
        $this->expectStatus(200);
        self::assertStringNotContainsString('invoice_issuer', (string) $b->getResponse()->getContent());
        self::assertStringContainsString('managed elsewhere', (string) $b->getResponse()->getContent());
    }

    public function testSettingsPageOff(): void
    {
        $b = $this->ui(['ui' => ['enabled' => true, 'settings_page' => false]]);
        $b->request('GET', '/settings/invoicing');
        $this->expectStatus(404);
        $b->request('GET', '/invoices');
        $this->expectStatus(200);
    }

    /**
     * No amount of the tenant's invoice, no currency.
     *
     * @param list<string> $amounts
     */
    private function assertNoAmount(string $output, array $amounts): void
    {
        foreach ($amounts as $amount) {
            self::assertStringNotContainsString($amount, $output);
        }
        self::assertStringNotContainsString('EUR', $output);
        self::assertStringNotContainsString('€', $output);
    }

    private function expectStatus(int $status): void
    {
        self::assertSame($status, $this->browser->getResponse()->getStatusCode(), substr((string) $this->browser->getResponse()->getContent(), 0, 3000));
    }
}
