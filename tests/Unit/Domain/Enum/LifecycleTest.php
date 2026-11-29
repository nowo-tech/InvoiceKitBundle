<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Enum;

use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use PHPUnit\Framework\TestCase;

use function in_array;

final class LifecycleTest extends TestCase
{
    public function testActionTable(): void
    {
        foreach (InvoiceAction::cases() as $action) {
            $draft = in_array($action, [InvoiceAction::Edit, InvoiceAction::Delete, InvoiceAction::Issue, InvoiceAction::Preview], true);
            self::assertSame($draft, Lifecycle::Draft->allows($action), $action->value);
        }
        self::assertTrue(Lifecycle::Issued->allows(InvoiceAction::Send));
        self::assertTrue(Lifecycle::Voided->allows(InvoiceAction::Pdf));
        self::assertTrue(Lifecycle::Voided->allows(InvoiceAction::InternalNotes));
        self::assertFalse(Lifecycle::Cancelled->allows(InvoiceAction::Send));
        self::assertFalse(Lifecycle::Withdrawn->allows(InvoiceAction::Send));
        self::assertFalse(Lifecycle::Issued->allows(InvoiceAction::Edit));
        self::assertFalse(Lifecycle::Draft->isIssued());
        self::assertTrue(Lifecycle::Converted->isIssued());
    }
}
