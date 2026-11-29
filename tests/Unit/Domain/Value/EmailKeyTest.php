<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Value;

use Normalizer;
use Nowo\InvoiceKitBundle\Domain\Value\Text;
use PHPUnit\Framework\TestCase;

use function class_exists;
use function mb_strlen;
use function mb_strtolower;
use function str_repeat;

/**
 * The e-mail key of the GDPR lookups (audit ZEV-v-I2): NFC, then lower case, and never longer than the column.
 */
final class EmailKeyTest extends TestCase
{
    public function testLowerCase(): void
    {
        self::assertSame('ana.garcia@example.com', Text::emailKey('Ana.Garcia@Example.COM'));
        self::assertSame(Text::emailKey('ANA@EXAMPLE.COM'), Text::emailKey(Text::emailKey('ANA@EXAMPLE.COM')));
    }

    public function testNfcAndNfdSpellingsMatch(): void
    {
        if (!class_exists(Normalizer::class)) {
            self::markTestSkipped('The NFC form needs the intl extension.');
        }
        // "José" precomposed (U+00E9) and decomposed (e + U+0301), in two cases.
        self::assertSame(Text::emailKey("jos\u{00E9}@example.com"), Text::emailKey("JOSE\u{0301}@example.com"));
        self::assertSame("jos\u{00E9}@example.com", Text::emailKey("JOSE\u{0301}@example.com"));
        // Invalid UTF-8 cannot be normalised: it is only lower-cased (mb_strtolower replaces the invalid byte).
        self::assertSame(mb_strtolower("A\xFF@example.com", 'UTF-8'), Text::emailKey("A\xFF@example.com"));
    }

    public function testTheLongestKeysFitTheColumn(): void
    {
        // `İ` lower-cases to two code points: a 254-character address gives a key longer than 254.
        $dotted = 'a@' . str_repeat("\u{0130}", 248) . '.com';
        self::assertTrue(Text::isEmail($dotted));
        self::assertSame(254, mb_strlen($dotted));
        self::assertSame(502, mb_strlen(Text::emailKey($dotted)));
        self::assertLessThanOrEqual(Text::EMAIL_KEY_LENGTH, mb_strlen(Text::emailKey($dotted)));
        if (class_exists(Normalizer::class)) {
            // U+FB2C (a Hebrew presentation form) is three code points in NFC: the worst case, 3 × 254 at most.
            $expanding = 'a@' . str_repeat("\u{FB2C}", 248) . '.com';
            self::assertTrue(Text::isEmail($expanding));
            self::assertLessThanOrEqual(Text::EMAIL_KEY_LENGTH, mb_strlen(Text::emailKey($expanding)));
        }
    }
}
