<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function is_string;
use function sprintf;

/**
 * Build-time checks of an enabled kit: DoctrineBundle and NowoTransactionDoctrineBundle are registered (the write unit
 * and the commit ledger behind `CONFLICT_002`), the configured private entity manager is declared, and
 * `security.allow_unauthenticated` is never used in prod. Aliases the write unit.
 */
final class InvoiceKitPass implements CompilerPassInterface
{
    /**
     * Runs the checks.
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('nowo_invoice_kit.enabled') || $container->getParameter('nowo_invoice_kit.enabled') !== true) {
            return;
        }
        if (!$container->has('doctrine')) {
            throw new LogicException('nowo_invoice_kit needs DoctrineBundle with the ORM: install and enable doctrine/doctrine-bundle.');
        }
        if (!$container->has('nowo_transaction_doctrine.write_unit')) {
            throw new LogicException('nowo_invoice_kit needs Nowo\\TransactionDoctrine\\Symfony\\NowoTransactionDoctrineBundle (nowo-tech/transaction-doctrine, already installed): add it to config/bundles.php.');
        }
        $container->setAlias('nowo_invoice_kit.write_unit', 'nowo_transaction_doctrine.write_unit');
        $name = $container->getParameter('nowo_invoice_kit.doctrine.entity_manager');
        if (is_string($name) && $name !== '' && !$container->has('doctrine.orm.' . $name . '_entity_manager')) {
            throw new LogicException(sprintf('nowo_invoice_kit.doctrine.entity_manager is "%s" but doctrine.orm.entity_managers.%s is not declared: add it or set nowo_invoice_kit.doctrine.entity_manager to null to use the default entity manager with explicit transactions.', $name, $name));
        }
        if ($container->getParameter('nowo_invoice_kit.security.allow_unauthenticated') === true && $container->getParameter('kernel.environment') === 'prod') {
            throw new LogicException('nowo_invoice_kit.security.allow_unauthenticated is for development and demos only: it is refused in prod.');
        }
    }
}
