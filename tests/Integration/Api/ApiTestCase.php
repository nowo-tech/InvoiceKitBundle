<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Api;

use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\ContainerInterface;

use function array_key_exists;
use function array_replace_recursive;
use function assert;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function str_replace;
use function strtoupper;

use const JSON_THROW_ON_ERROR;

/**
 * Helpers of the API tests: a kernel with the API on, the issuer, JSON requests.
 */
abstract class ApiTestCase extends KernelTestCase
{
    /** The API base path. */
    protected const BASE = '/api/invoicing/v1';

    /**
     * @param array<string, mixed> $config
     */
    protected function api(array $config = []): ContainerInterface
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive(['api' => ['enabled' => true, 'http' => ['enabled' => true]]], $config);

        return $this->boot($merged, null, ['nowo_invoice_kit_api']);
    }

    protected function browser(ContainerInterface $c): KernelBrowser
    {
        $browser = $c->get('test.client');
        assert($browser instanceof KernelBrowser);
        $browser->catchExceptions(false);
        $browser->disableReboot();

        return $browser;
    }

    protected function issuer(ContainerInterface $c): void
    {
        $this->service($c, InvoiceSettingsServiceInterface::class)->updateIssuer(new IssuerInput(new IssuerProfile('Seller SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 1', null, '28013', 'Madrid'), iban: new Iban('ES9121000418450200051332'))), 0);
    }

    /**
     * Sends a JSON request; the decoded body.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    protected function json(KernelBrowser $browser, string $method, string $path, ?array $body = null, array $headers = [], string $type = 'application/json'): array
    {
        $server = ['CONTENT_TYPE' => $type];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $browser->request($method, self::BASE . $path, [], [], $server, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR));
        $decoded = json_decode((string) $browser->getResponse()->getContent(), true);
        $out     = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * The value at a path of nested arrays, null when missing.
     */
    protected static function dig(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * A scalar as a string ('' otherwise).
     */
    protected static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    /**
     * An integer (0 otherwise).
     */
    protected static function int(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }

    /**
     * A draft body.
     *
     * @return array<string, mixed>
     */
    protected static function draftBody(): array
    {
        return [
            'customer' => ['name' => 'Buyer SL', 'country' => 'ES', 'tax_id' => 'B12345674', 'address_line1' => 'Calle 1', 'postal_code' => '28001', 'city' => 'Madrid', 'email' => 'buyer@example.com'],
            'lines'    => [['description' => 'Consulting', 'quantity_e4' => 10_000, 'unit_price' => 10_000, 'tax_rate_e4' => 210_000]],
        ];
    }
}
