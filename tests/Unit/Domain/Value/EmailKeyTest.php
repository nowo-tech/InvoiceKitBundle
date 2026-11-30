<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Value;

use Nowo\InvoiceKitBundle\Domain\Value\Text;
use PHPUnit\Framework\TestCase;

use function dirname;
use function escapeshellarg;
use function exec;
use function implode;
use function json_decode;
use function mb_strlen;
use function mb_strtolower;
use function str_repeat;
use function var_export;

use const PHP_BINARY;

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
        // U+FB2C (a Hebrew presentation form) is three code points in NFC: the worst case, 3 × 254 at most.
        $expanding = 'a@' . str_repeat("\u{FB2C}", 248) . '.com';
        self::assertTrue(Text::isEmail($expanding));
        self::assertLessThanOrEqual(Text::EMAIL_KEY_LENGTH, mb_strlen(Text::emailKey($expanding)));
    }

    public function testTheKeyIsNfcWithoutTheIntlExtension(): void
    {
        // Audit ZEX-I3: `symfony/polyfill-intl-normalizer` is required, so the NFC form never depends on ext-intl. A
        // child PHP without ini file (`-n`: no intl) loads the polyfill's Normalizer and the key function, and must give
        // the same keys as this process.
        $root = dirname(__DIR__, 4);
        $code = implode('; ', [
            'require ' . var_export($root . '/vendor/symfony/polyfill-intl-normalizer/Normalizer.php', true),
            'require ' . var_export($root . '/vendor/symfony/polyfill-intl-normalizer/Resources/stubs/Normalizer.php', true),
            'require ' . var_export($root . '/src/Domain/Value/Text.php', true),
            'echo json_encode([extension_loaded("intl"), class_exists("Normalizer"), Nowo\\InvoiceKitBundle\\Domain\\Value\\Text::emailKey("JOSE\u{0301}@example.com"), Nowo\\InvoiceKitBundle\\Domain\\Value\\Text::emailKey("A\xFF@example.com")])',
        ]) . ';';
        // mbstring is built in (the dev image: the first run) or a shared extension (a CI runner: the second run loads it).
        $out = '';
        foreach (['', ' -d extension=mbstring'] as $extension) {
            exec(escapeshellarg(PHP_BINARY) . ' -n -d display_errors=1' . $extension . ' -r ' . escapeshellarg($code) . ' 2>/dev/null', $lines, $exit);
            $out   = implode("\n", $lines);
            $lines = [];
            if ($exit === 0) {
                break;
            }
        }

        self::assertSame(0, $exit, $out);
        self::assertSame([false, true, "jos\u{00E9}@example.com", Text::emailKey("A\xFF@example.com")], json_decode($out, true));
    }
}
