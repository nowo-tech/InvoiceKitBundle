<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Tax;

use Nowo\InvoiceKitBundle\Domain\Exception\AmountOverflowException;
use Nowo\InvoiceKitBundle\Domain\Tax\Rounding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use const PHP_INT_MAX;

final class RoundingTest extends TestCase
{
    public function testHalfAwayFromZero(): void
    {
        self::assertSame(3, Rounding::mulDiv(5, 1, 2));
        self::assertSame(-3, Rounding::mulDiv(-5, 1, 2));
        self::assertSame(-3, Rounding::mulDiv(5, -1, 2));
        self::assertSame(3, Rounding::mulDiv(-5, -1, 2));
        self::assertSame(2, Rounding::mulDiv(7, 1, 3));
        self::assertSame(0, Rounding::mulDiv(0, 0, 3));
        self::assertSame(2100, Rounding::mulDiv(10_000, 210_000, 1_000_000));
        self::assertSame(PHP_INT_MAX, Rounding::mulDiv(PHP_INT_MAX, 1, 1));
        self::assertSame(-6, Rounding::mul(2, -3));
        self::assertSame(0, Rounding::mul(0, PHP_INT_MAX));
        self::assertSame(5, Rounding::add(2, 3));
        self::assertSame(-5, Rounding::add(-2, -3));
    }

    /**
     * @return iterable<string, array{callable(): int}>
     */
    public static function overflows(): iterable
    {
        yield 'zero divisor' => [static fn (): int => Rounding::mulDiv(1, 1, 0)];
        yield 'min a' => [static fn (): int => Rounding::mulDiv(-PHP_INT_MAX - 1, 1, 1)];
        yield 'min b' => [static fn (): int => Rounding::mulDiv(1, -PHP_INT_MAX - 1, 1)];
        yield 'quotient' => [static fn (): int => Rounding::mulDiv(PHP_INT_MAX, 2, 1)];
        yield 'remainder' => [static fn (): int => Rounding::mulDiv(PHP_INT_MAX - 1, PHP_INT_MAX, PHP_INT_MAX)];
        yield 'final add' => [static fn (): int => Rounding::mulDiv(2_635_249_153_387_078_803, 7, 2)];
        yield 'mul' => [static fn (): int => Rounding::mul(PHP_INT_MAX, 2)];
        yield 'mul min' => [static fn (): int => Rounding::mul(-PHP_INT_MAX - 1, 1)];
        yield 'add up' => [static fn (): int => Rounding::add(PHP_INT_MAX, 1)];
        yield 'add down' => [static fn (): int => Rounding::add(-PHP_INT_MAX, -2)];
    }

    #[DataProvider('overflows')]
    public function testOverflowIsRefused(callable $call): void
    {
        $this->expectException(AmountOverflowException::class);
        $call();
    }
}
