<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSourceProviderInterface;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\Type\UtcDateTimeType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\InvoiceKitPass;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\TwigNamespacePass;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\ParameterFlattener;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function array_key_exists;
use function is_array;
use function is_string;

/**
 * Tenant-aware invoicing (contract docs/CONTRACT.md). 0.1.0 ships block A: issuer, series, drafts, the issue with
 * gapless numbers, the stored PDF and sending, the JSON API and the UiKit + FormKit pages. Off by default (FR-001: no
 * services, routes or mapping while `enabled` is false).
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class NowoInvoiceKitBundle extends AbstractBundle
{
    /** Configuration root and container parameter prefix. */
    public const ALIAS = 'nowo_invoice_kit';

    /** Translation domain and Twig namespace (REQ-TWIG-002). */
    public const TRANSLATION_DOMAIN = 'NowoInvoiceKitBundle';

    /** FormKit profile of the bundle's forms. */
    public const FORM_PROFILE = 'invoice_kit';

    /** Doctrine mapping name. */
    public const MAPPING_NAME = 'NowoInvoiceKitBundle';

    protected string $extensionAlias = self::ALIAS;

    /**
     * The bundle's resources live in `src/Resources`.
     */
    public function getPath(): string
    {
        return __DIR__;
    }

    /**
     * Adds the build checks and the autoconfiguration of the source providers.
     */
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->registerForAutoconfiguration(InvoiceSourceProviderInterface::class)->addTag(InvoiceSourceProviderInterface::TAG);
        $container->addCompilerPass(new InvoiceKitPass());
        $container->addCompilerPass(new TwigNamespacePass());
    }

    /**
     * Defines the strict configuration tree (contract §17).
     */
    public function configure(DefinitionConfigurator $definition): void
    {
        ConfigurationTree::define($definition->rootNode());
    }

    /**
     * With `enabled: true`: the UTC type, the XML mapping on the kit's entity manager and the FormKit profile.
     */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $enabled = false;
        $manager = self::ALIAS;
        foreach ($builder->getExtensionConfig(self::ALIAS) as $config) {
            $config   = is_array($config) ? $config : [];
            $enabled  = array_key_exists('enabled', $config) ? $config['enabled'] === true : $enabled;
            $doctrine = is_array($config['doctrine'] ?? null) ? $config['doctrine'] : [];
            if (array_key_exists('entity_manager', $doctrine)) {
                $manager = is_string($doctrine['entity_manager']) && $doctrine['entity_manager'] !== '' ? $doctrine['entity_manager'] : 'default';
            }
        }
        if (!$enabled) {
            return;
        }
        if ($builder->hasExtension('nowo_form_kit')) {
            $builder->prependExtensionConfig('nowo_form_kit', ['profiles' => [self::FORM_PROFILE => [
                'alias'                           => self::FORM_PROFILE,
                'translation_domain'              => self::TRANSLATION_DOMAIN,
                'convention_requires_translation' => true,
                'defaults'                        => ['attr' => ['class' => 'nowo-ui-input'], 'row_attr' => []],
            ]]]);
        }
        if (!$builder->hasExtension('doctrine')) {
            return;
        }
        $builder->prependExtensionConfig('doctrine', ['dbal' => ['types' => [UtcDateTimeType::NAME => UtcDateTimeType::class]]]);
        if ($manager !== 'default' && !$this->declares($builder, $manager)) {
            // The private entity manager is the host's to declare: InvoiceKitPass fails the build with the fix instead of
            // creating one silently (which could also become the host's default manager).
            return;
        }
        $builder->prependExtensionConfig('doctrine', ['orm' => ['entity_managers' => [$manager => ['mappings' => [self::MAPPING_NAME => [
            'type'      => 'xml',
            'dir'       => __DIR__ . '/Resources/config/doctrine',
            'prefix'    => 'Nowo\\InvoiceKitBundle\\Domain\\Model',
            'is_bundle' => false,
        ]]]]]]);
    }

    /**
     * Whether the host's Doctrine configuration declares the entity manager.
     */
    private function declares(ContainerBuilder $builder, string $manager): bool
    {
        foreach ($builder->getExtensionConfig('doctrine') as $doctrine) {
            $doctrine = is_array($doctrine) ? $doctrine : [];
            $orm      = is_array($doctrine['orm'] ?? null) ? $doctrine['orm'] : [];
            if (is_array($orm['entity_managers'] ?? null) && array_key_exists($manager, $orm['entity_managers'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Publishes the configuration as parameters (never the secret keys) and, with `enabled: true`, registers the
     * services and aliases the entity manager.
     *
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $parameters = $container->parameters();
        $published  = $config;
        if (is_array($published['secrets'] ?? null)) {
            unset($published['secrets']['keys']);
        }
        foreach (ParameterFlattener::flatten(self::ALIAS, $published) as $name => $value) {
            $parameters->set($name, $value);
        }
        /** @var array{enabled: bool, doctrine: array{entity_manager: ?string}, api: array{prefix: string}} $typed */
        $typed = $config;
        $parameters->set(self::ALIAS . '.api_prefix', $typed['api']['prefix']);
        $parameters->set(self::ALIAS . '.api_path', $typed['api']['prefix'] . '/invoicing/v1');
        if (!$typed['enabled']) {
            return;
        }
        $manager = $typed['doctrine']['entity_manager'];
        $builder->setAlias(self::ALIAS . '.entity_manager', is_string($manager) && $manager !== '' ? 'doctrine.orm.' . $manager . '_entity_manager' : 'doctrine.orm.entity_manager')->setPublic(true);
        ServiceDefinitions::register($container, $config);
    }
}
