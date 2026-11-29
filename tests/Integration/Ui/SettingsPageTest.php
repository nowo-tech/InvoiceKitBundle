<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Ui;

use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\KitIssuerProvider;

use function substr;

/**
 * The settings page (contract §16): issuer (kit storage) and retention / e-mail template, their refusals, the
 * provider mode and the switched-off settings loader.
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

    private function expectStatus(int $status): void
    {
        self::assertSame($status, $this->browser->getResponse()->getStatusCode(), substr((string) $this->browser->getResponse()->getContent(), 0, 3000));
    }
}
