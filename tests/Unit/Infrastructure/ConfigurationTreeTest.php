<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Infrastructure;

use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\ParameterFlattener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;

use function array_slice;

final class ConfigurationTreeTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function process(array $config): array
    {
        $tree = new TreeBuilder('nowo_invoice_kit');
        ConfigurationTree::define($tree->getRootNode());

        $processed = (new Processor())->process($tree->buildTree(), [$config]);
        $out       = [];
        foreach ($processed as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    public function testDefaults(): void
    {
        $config = $this->process([]);
        self::assertFalse($config['enabled']);
        self::assertSame(['link_provider' => null, 'system_actor' => 'system'], $config['payments']);
        self::assertSame(['nowo_invoice_kit.enabled' => false], array_slice(ParameterFlattener::flatten('nowo_invoice_kit', $config), 0, 1));
        self::assertSame(['a', 'b'], ConfigurationTree::keyIds(['a' => 'x', 'b' => 'y']));
        self::assertTrue(ConfigurationTree::keys(['k1' => 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=']));
        self::assertFalse(ConfigurationTree::keys(['k1' => 'c2hvcnQ=']));
        self::assertFalse(ConfigurationTree::keys([0 => 'x']));
        // %env(INVOICE_KIT_KEY)% at build time: only the id is checked, the box checks the value at runtime.
        self::assertTrue(ConfigurationTree::keys(['k1' => 'env_0123456789abcdef_INVOICE_KIT_KEY_0123456789abcdef0123456789abcdef']));
        self::assertFalse(ConfigurationTree::keys(['K 1' => 'env_0123456789abcdef_INVOICE_KIT_KEY_0123456789abcdef0123456789abcdef']));
        self::assertFalse(ConfigurationTree::keys(['k1' => 'env_INVOICE_KIT_KEY']));
    }

    public function testAKeyFromAnEnvPlaceholderIsAccepted(): void
    {
        $placeholder = (new EnvPlaceholderParameterBag())->get('env(INVOICE_KIT_KEY)');
        self::assertIsString($placeholder);
        $config = $this->process(['secrets' => ['keys' => ['k2026' => $placeholder]]]);
        self::assertIsArray($config['secrets']);
        self::assertSame(['k2026' => $placeholder], $config['secrets']['keys']);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'number format' => [['series' => ['defaults' => ['invoice' => 'F{NUM}{NUM}']]]];
        yield 'issuer provider missing' => [['issuer' => ['storage' => 'provider']]];
        yield 'mailer without from' => [['mail' => ['symfony_mailer' => ['enabled' => true]]]];
        yield 'bad key' => [['secrets' => ['keys' => ['k1' => 'nope']]]];
        yield 'bad interval' => [['rate_limits' => ['send' => ['interval' => 'soon']]]];
        yield 'bad prefix' => [['api' => ['prefix' => 'api']]];
        yield 'bad table prefix' => [['doctrine' => ['table_prefix' => 'X']]];
        yield 'bad currency' => [['money' => ['default_currency' => 'XXX']]];
        yield 'bad key id' => [['secrets' => ['doctrine_encrypt' => ['key_id' => 'BAD ID']]]];
        yield 'bad system actor' => [['payments' => ['system_actor' => "two\nlines"]]];
        yield 'system actor not a string' => [['payments' => ['system_actor' => 5]]];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalid')]
    public function testInvalid(array $config): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }
}
