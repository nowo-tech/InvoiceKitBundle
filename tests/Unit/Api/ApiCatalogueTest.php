<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Api;

use Nowo\InvoiceKitBundle\Api\InvoiceApiOperation;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api\InvoiceApiRouteLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

use function count;
use function dirname;
use function file_get_contents;
use function is_array;
use function is_string;
use function json_decode;
use function strtolower;

use const JSON_THROW_ON_ERROR;

/**
 * The operation enum, the route loader, the contract catalogue and the OpenAPI document describe the same operations.
 */
final class ApiCatalogueTest extends TestCase
{
    public function testEnumMatchesTheCatalogue(): void
    {
        $catalogue = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Contract/invoicing-api-v1.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($catalogue);
        $operations = $catalogue['operations'];
        self::assertIsArray($operations);
        self::assertCount(count(InvoiceApiOperation::cases()), $operations);
        foreach ($operations as $entry) {
            self::assertIsArray($entry);
            self::assertIsString($entry['name']);
            $operation = InvoiceApiOperation::from($entry['name']);
            self::assertSame($entry['tool'], $operation->tool());
            self::assertSame($entry['level'], $operation->level()->value);
            $ticks = ['amounts'];
            if ($operation->destructive()) {
                $ticks[] = 'destructive';
            }
            if ($operation->fiscal()) {
                $ticks[] = 'fiscal';
            }
            self::assertSame($entry['ticks'], $ticks);
        }
    }

    public function testRoutesAndOpenApiCoverEveryOperation(): void
    {
        $spec = Yaml::parseFile(dirname(__DIR__, 3) . '/docs/openapi/invoicing-v1.yaml');
        self::assertIsArray($spec);
        $ids   = [];
        $paths = $spec['paths'] ?? null;
        self::assertIsArray($paths);
        foreach ($paths as $path => $methods) {
            self::assertIsArray($methods);
            foreach ($methods as $method => $operation) {
                if (is_array($operation) && is_string($operation['operationId'] ?? null)) {
                    $ids[$operation['operationId']] = [$method, $path];
                }
            }
        }
        $routes = [];
        foreach (InvoiceApiRouteLoader::ROUTES as [$method, $path, $operation]) {
            $routes[$operation->value] = [strtolower($method), $path];
        }
        foreach (InvoiceApiOperation::cases() as $operation) {
            self::assertSame($routes[$operation->value] ?? null, $ids[$operation->value] ?? null);
        }
    }
}
