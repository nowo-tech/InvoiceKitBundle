<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Ui;

use Closure;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function array_replace_recursive;

/**
 * Boots a kernel with the pages on and a browser on it.
 */
abstract class UiTestCase extends KernelTestCase
{
    protected ContainerInterface $c;

    protected KernelBrowser $browser;

    /**
     * Boots the pages (`$config` merged) on a host (default: the standard one).
     *
     * @param array<string, mixed> $config
     * @param Closure(ContainerConfigurator, string): void|null $host
     */
    protected function ui(array $config = [], ?Closure $host = null): KernelBrowser
    {
        /** @var array<string, mixed> $merged */
        $merged  = array_replace_recursive(['ui' => ['enabled' => true]], $config);
        $this->c = $this->boot($merged, $host, ['nowo_invoice_kit_ui', 'nowo_invoice_kit_settings_ui']);
        $browser = $this->c->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $browser);
        $browser->disableReboot();
        $this->browser = $browser;

        return $browser;
    }

    /**
     * A draft with one line and a business customer; its id.
     */
    protected function draft(string $currency = 'EUR'): string
    {
        return $this->service($this->c, InvoiceDraftServiceInterface::class)->createBlank(new DraftInput(
            customer: new CustomerSnapshot('Buyer SL', new PostalAddress('ES', 'Calle 1', null, '28001', 'Madrid'), new TaxId('B12345674', 'ES'), 'buyer@example.com'),
            currency: $currency,
            paymentTerms: 'Transfer in 30 days',
            customerNotes: 'Thanks',
            lines: [new DraftLineInput('Consulting <b>', 15_000, 10_000, 210_000, discountPercentE4: 100_000, sku: 'SKU-1'), new DraftLineInput('Exempt course', 10_000, 5_000, 0, TaxCategory::Exempt, discountMinor: 100, exemptionCode: ExemptionCode::E1, exemptionReason: 'Education')],
        ));
    }

    /**
     * The kit-stored issuer.
     */
    protected function issuer(): void
    {
        $this->service($this->c, InvoiceSettingsServiceInterface::class)->updateIssuer(new IssuerInput(new IssuerProfile('Seller SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 1', null, '28013', 'Madrid'), iban: new Iban('ES9121000418450200051332'))), 0);
    }

    /**
     * An issued invoice; its id.
     */
    protected function issued(): string
    {
        $this->issuer();
        $id = $this->draft();
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($id, $this->version($id));

        return $id;
    }

    /**
     * The version of an invoice.
     */
    protected function version(string $id): int
    {
        return $this->service($this->c, InvoiceReaderInterface::class)->get($id)->invoice->version;
    }
}
