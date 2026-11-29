<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Infrastructure;

use LogicException;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\InvoiceKitPass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class InvoiceKitPassTest extends TestCase
{
    private function container(bool $doctrine, bool $writeUnit, ?string $manager = null, bool $anonymous = false, string $env = 'test'): ContainerBuilder
    {
        $c = new ContainerBuilder();
        $c->setParameter('nowo_invoice_kit.enabled', true);
        $c->setParameter('nowo_invoice_kit.doctrine.entity_manager', $manager);
        $c->setParameter('nowo_invoice_kit.security.allow_unauthenticated', $anonymous);
        $c->setParameter('kernel.environment', $env);
        if ($doctrine) {
            $c->register('doctrine', stdClass::class);
        }
        if ($writeUnit) {
            $c->register('nowo_transaction_doctrine.write_unit', stdClass::class);
        }

        return $c;
    }

    public function testDisabledDoesNothing(): void
    {
        $c = new ContainerBuilder();
        (new InvoiceKitPass())->process($c);
        $c->setParameter('nowo_invoice_kit.enabled', false);
        (new InvoiceKitPass())->process($c);
        self::assertFalse($c->hasAlias('nowo_invoice_kit.write_unit'));
    }

    public function testChecks(): void
    {
        foreach ([[false, true, null, false, 'test'], [true, false, null, false, 'test'], [true, true, 'missing', false, 'test'], [true, true, null, true, 'prod']] as [$doctrine, $unit, $manager, $anonymous, $env]) {
            try {
                (new InvoiceKitPass())->process($this->container($doctrine, $unit, $manager, $anonymous, $env));
                self::fail('LogicException expected.');
            } catch (LogicException) {
                self::addToAssertionCount(1);
            }
        }
        $ok = $this->container(true, true, 'kit', true);
        $ok->register('doctrine.orm.kit_entity_manager', stdClass::class);
        (new InvoiceKitPass())->process($ok);
        self::assertTrue($ok->hasAlias('nowo_invoice_kit.write_unit'));
    }
}
