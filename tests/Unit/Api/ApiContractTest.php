<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Api;

use Nowo\InvoiceKitBundle\Api\InvoiceApiGrant;
use Nowo\InvoiceKitBundle\Api\InvoiceApiLevel;
use Nowo\InvoiceKitBundle\Api\InvoiceApiOperation;
use Nowo\InvoiceKitBundle\Api\InvoiceApiReach;
use Nowo\InvoiceKitBundle\Api\InvoiceApiResult;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use PHPUnit\Framework\TestCase;

/**
 * Levels, grants, reach, operations and results of the API contract.
 */
final class ApiContractTest extends TestCase
{
    public function testLevels(): void
    {
        self::assertTrue(InvoiceApiLevel::Manage->includes(InvoiceApiLevel::Issue));
        self::assertTrue(InvoiceApiLevel::Issue->includes(InvoiceApiLevel::View));
        self::assertFalse(InvoiceApiLevel::View->includes(InvoiceApiLevel::Issue));
        self::assertFalse(InvoiceApiLevel::Issue->includes(InvoiceApiLevel::Manage));
    }

    public function testGrants(): void
    {
        self::assertFalse((new InvoiceApiGrant(InvoiceApiLevel::Manage))->covers(InvoiceApiOperation::InvoiceGet));
        self::assertTrue((new InvoiceApiGrant(InvoiceApiLevel::View, true))->covers(InvoiceApiOperation::InvoiceGet));
        self::assertFalse((new InvoiceApiGrant(InvoiceApiLevel::View, true))->covers(InvoiceApiOperation::DraftCreate));
        self::assertFalse((new InvoiceApiGrant(InvoiceApiLevel::Issue, true))->covers(InvoiceApiOperation::DraftDelete));
        self::assertTrue((new InvoiceApiGrant(InvoiceApiLevel::Issue, true, true))->covers(InvoiceApiOperation::DraftDelete));
        self::assertFalse((new InvoiceApiGrant(InvoiceApiLevel::Issue, true, true))->covers(InvoiceApiOperation::InvoiceIssue));
        self::assertTrue((new InvoiceApiGrant(InvoiceApiLevel::Issue, true, false, true))->covers(InvoiceApiOperation::InvoiceSend));
    }

    public function testReach(): void
    {
        $a = new TenantRef('a');
        self::assertTrue(InvoiceApiReach::everything()->allows($a));
        self::assertFalse(InvoiceApiReach::everything(['a'])->allows($a));
        self::assertTrue(InvoiceApiReach::limitedTo(['a'])->allows($a));
        self::assertFalse(InvoiceApiReach::limitedTo(['b'])->allows($a));
    }

    public function testOperations(): void
    {
        foreach (InvoiceApiOperation::cases() as $operation) {
            self::assertMatchesRegularExpression('/\Ainvoice_[a-z_]+\z/', $operation->tool());
            self::assertSame($operation->level() === InvoiceApiLevel::Issue, $operation->writes());
        }
        self::assertTrue(InvoiceApiOperation::DraftUpdate->versioned());
        self::assertFalse(InvoiceApiOperation::InvoiceSend->versioned());
    }

    public function testResults(): void
    {
        $ok = InvoiceApiResult::ok(['a' => 1], 201, ['page' => 1]);
        self::assertTrue($ok->isOk());
        self::assertSame(['data' => ['a' => 1], 'meta' => ['page' => 1]], $ok->body);
        self::assertSame(['data' => []], InvoiceApiResult::ok([])->body);
        $error = InvoiceApiResult::error(409, 'INV_001', 'Stale.', ['x' => 1], ['Retry-After' => '2']);
        self::assertFalse($error->isOk());
        self::assertSame(['error' => ['code' => 'INV_001', 'message' => 'Stale.', 'details' => ['x' => 1]]], $error->body);
        self::assertSame(['error' => ['code' => 'INV_001', 'message' => 'Stale.']], InvoiceApiResult::error(409, 'INV_001', 'Stale.')->body);
    }
}
