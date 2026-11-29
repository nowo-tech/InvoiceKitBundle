<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use LogicException;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\Host;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\KernelTestCase;

/**
 * The private entity manager is the host's to declare: without it the kit maps nothing and the build fails with the fix
 * (instead of creating a manager that could become the host's default one).
 */
final class UndeclaredManagerTest extends KernelTestCase
{
    public function testUndeclaredPrivateManagerFailsTheBuild(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('doctrine.orm.entity_managers.nowo_invoice_kit is not declared');
        $this->boot([], Host::shared(), [], false);
    }
}
