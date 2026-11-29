<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle;

use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Tenant-aware invoicing (contract docs/CONTRACT.md). 0.1.0 ships block A: issuer, series, drafts, the issue with
 * gapless numbers, the stored PDF and sending, the JSON API and the UiKit + FormKit pages. Off by default.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class NowoInvoiceKitBundle extends AbstractBundle
{
    /** Configuration root and container parameter prefix. */
    public const ALIAS = 'nowo_invoice_kit';

    protected string $extensionAlias = self::ALIAS;

    /**
     * The bundle's resources live in `src/Resources`.
     */
    public function getPath(): string
    {
        return __DIR__;
    }

    /**
     * Defines the strict configuration tree (contract §17).
     */
    public function configure(DefinitionConfigurator $definition): void
    {
        ConfigurationTree::define($definition->rootNode());
    }
}
