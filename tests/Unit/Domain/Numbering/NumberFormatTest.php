<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Numbering;

use Nowo\InvoiceKitBundle\Domain\Numbering\NumberFormat;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class NumberFormatTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function formats(): iterable
    {
        yield 'default' => ['F{YYYY}-{NUM:5}', []];
        yield 'monthly' => ['F{YY}{MM}/{NUM}', []];
        yield 'series' => ['{SERIES}-{YYYY}-{NUM:4}', []];
        yield 'bad char' => ['F {NUM}', ['error.number_format_chars']];
        yield 'bad token' => ['F{DD}{NUM}', ['error.number_format_token']];
        yield 'no counter' => ['F{YYYY}', ['error.number_format_counter']];
        yield 'two counters' => ['{NUM}{NUM}', ['error.number_format_counter']];
        yield 'padding' => ['F{NUM:11}', ['error.number_format_padding']];
        yield 'month without year' => ['F{MM}{NUM}', ['error.number_format_month']];
        yield 'too long' => [str_repeat('A', 51) . '{NUM}', ['error.number_format_too_long']];
    }

    /**
     * @param list<string> $violations
     */
    #[DataProvider('formats')]
    public function testValidate(string $format, array $violations): void
    {
        self::assertSame($violations, NumberFormat::validate($format));
    }

    public function testRender(): void
    {
        $date = new DateImmutable('2026-03-07');
        self::assertSame('F2026-00042', NumberFormat::render('F{YYYY}-{NUM:5}', $date, 42));
        self::assertSame('F2026-#', NumberFormat::scope('F{YYYY}-{NUM:5}', $date));
        self::assertSame('F2603/123456', NumberFormat::render('F{YY}{MM}/{NUM:3}', $date, 123456));
        self::assertSame('PRO-2026-0001', NumberFormat::render('{SERIES}-{YYYY}-{NUM:4}', $date, 1, 'pro'));
        $number = NumberFormat::number('{SERIES}{NUM}', $date, 9, 'ab');
        self::assertSame('AB9', $number->value);
        self::assertSame('AB#', $number->periodKey);
        self::assertSame('ab', $number->seriesKey);
    }

    /**
     * @return iterable<string, array{string, string, bool, string, string}>
     */
    public static function overlaps(): iterable
    {
        yield 'same' => ['F{YYYY}-{NUM}', 'F{YYYY}-{NUM}', true, '', ''];
        yield 'literal year' => ['F{YYYY}-{NUM:5}', 'F2026-{NUM}', true, '', ''];
        yield 'other prefix' => ['F{YYYY}-{NUM}', 'R{YYYY}-{NUM}', false, '', ''];
        yield 'separator' => ['F{YYYY}-{NUM}', 'F{YYYY}/{NUM}', false, '', ''];
        yield 'counter only vs year' => ['{NUM}', '{YYYY}{NUM}', true, '', ''];
        yield 'digit literal vs letter' => ['A{NUM}', '{NUM}', false, '', ''];
        yield 'series keys differ' => ['{SERIES}{NUM}', '{SERIES}{NUM}', false, 'a', 'b'];
        yield 'series key vs literal' => ['{SERIES}{NUM}', 'A{NUM}', true, 'a', ''];
        yield 'padding' => ['X{NUM:5}', 'X{NUM:2}', true, '', ''];
        yield 'length' => ['X{YY}', 'X{YYYY}{NUM}', false, '', ''];
    }

    #[DataProvider('overlaps')]
    public function testOverlaps(string $a, string $b, bool $expected, string $keyA, string $keyB): void
    {
        self::assertSame($expected, NumberFormat::overlaps($a, $b, $keyA, $keyB));
        self::assertSame($expected, NumberFormat::overlaps($b, $a, $keyB, $keyA));
    }
}
