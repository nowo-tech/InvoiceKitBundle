<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Nowo\InvoiceKitBundle\Application\DeliveryServiceInterface;
use Nowo\InvoiceKitBundle\Application\DocumentService;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoicePersonalDataInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceTotalsBySeriesInterface;
use Nowo\InvoiceKitBundle\Domain\Read\IssueOutcome;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestSeriesProvider;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestState;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shortcuts of the application tests: a booted container, the services, an issuer, drafts and issues.
 */
abstract class InvoiceTestCase extends KernelTestCase
{
    protected ContainerInterface $c;

    /**
     * Boots the kit (every double, the test series provider) with `$config` merged.
     *
     * @param array<string, mixed> $config
     */
    protected function kit(array $config = []): ContainerInterface
    {
        /** @var array<string, mixed> $merged */
        $merged  = array_replace_recursive(['series' => ['provider' => TestSeriesProvider::class]], $config);
        $this->c = $this->boot($merged);

        return $this->c;
    }

    /**
     * A private service through the test container.
     *
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    protected function inner(string $id): object
    {
        $container = $this->c->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $service = $container->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    protected function st(): TestState
    {
        return $this->state($this->c);
    }

    protected function clock(): MockClock
    {
        $clock = $this->c->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock;
    }

    protected function drafts(): InvoiceDraftServiceInterface
    {
        return $this->service($this->c, InvoiceDraftServiceInterface::class);
    }

    protected function issuerService(): InvoiceIssuerServiceInterface
    {
        return $this->service($this->c, InvoiceIssuerServiceInterface::class);
    }

    protected function reader(): InvoiceReaderInterface
    {
        return $this->service($this->c, InvoiceReaderInterface::class);
    }

    protected function totals(): InvoiceTotalsBySeriesInterface
    {
        return $this->service($this->c, InvoiceTotalsBySeriesInterface::class);
    }

    protected function delivery(): DeliveryServiceInterface
    {
        return $this->service($this->c, DeliveryServiceInterface::class);
    }

    protected function settings(): InvoiceSettingsServiceInterface
    {
        return $this->service($this->c, InvoiceSettingsServiceInterface::class);
    }

    protected function gdpr(): InvoicePersonalDataInterface
    {
        return $this->service($this->c, InvoicePersonalDataInterface::class);
    }

    protected function documents(): DocumentService
    {
        return $this->service($this->c, DocumentService::class);
    }

    /**
     * Stores a complete Spanish issuer (with an IBAN).
     */
    protected function issuer(?IssuerProfile $profile = null): void
    {
        $this->settings()->updateIssuer(new IssuerInput($profile ?? self::profile()), $this->settings()->get()->issuerVersion);
    }

    protected static function profile(string $country = 'ES', string $taxId = 'A58818501'): IssuerProfile
    {
        return new IssuerProfile('Seller SL', new TaxId($taxId, $country), new PostalAddress($country, 'Gran Via 1', null, '28013', 'Madrid'), 'Seller', 'seller@example.com', '+34 600', new Iban('ES9121000418450200051332'), 'CAIXESBBXXX', 'Seller SL', 15, 'Notes', 'Footer', null, 'data:image/png;base64,iVBORw0KGgo=');
    }

    protected static function customer(string $country = 'ES', ?string $postal = '28001', ?string $email = 'buyer@example.com'): CustomerSnapshot
    {
        return new CustomerSnapshot('Buyer SL', new PostalAddress($country, 'Calle 1', null, $postal, 'Madrid'), new TaxId('B12345674', $country), $email);
    }

    /**
     * A draft (one 100.00 line at 21 % by default); its id.
     *
     * @param list<DraftLineInput>|null $lines
     */
    protected function draft(?DraftInput $input = null, ?array $lines = null): string
    {
        return $this->drafts()->createBlank($input ?? new DraftInput(customer: self::customer(), lines: $lines ?? [new DraftLineInput('Consulting', 10_000, 10_000, 210_000)]));
    }

    protected function version(string $id): int
    {
        return $this->reader()->get($id)->invoice->version;
    }

    protected function issue(string $id, bool $confirm = false): IssueOutcome
    {
        return $this->issuerService()->issue($id, $this->version($id), new IssueOptions($confirm));
    }
}
