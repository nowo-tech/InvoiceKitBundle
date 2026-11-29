<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Yaml;

use function array_diff;
use function array_keys;
use function dirname;
use function file_get_contents;
use function is_array;
use function preg_match_all;
use function sort;

/**
 * The 7 catalogues hold the same keys (REQ-I18N-002), and every `error.*` key the code throws is translated.
 */
final class TranslationCatalogueTest extends TestCase
{
    private const LOCALES = ['en', 'es', 'it', 'fr', 'pt', 'de', 'nl'];

    public function testKeyParity(): void
    {
        $english = $this->keys('en');
        self::assertNotSame([], $english);
        foreach (self::LOCALES as $locale) {
            self::assertSame($english, $this->keys($locale), $locale);
        }
    }

    public function testThrownErrorKeysAreTranslated(): void
    {
        $keys  = $this->keys('en');
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/Application'));
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                preg_match_all("/'(error\\.[a-z_]+)'/", (string) file_get_contents($file->getPathname()), $m);
                foreach ($m[1] as $key) {
                    $found[$key] = true;
                }
            }
        }
        self::assertSame([], array_diff(array_keys($found), $keys));
    }

    /**
     * The flattened keys of a catalogue, sorted.
     *
     * @return list<string>
     */
    private function keys(string $locale): array
    {
        $tree = Yaml::parseFile(dirname(__DIR__, 2) . '/src/Resources/translations/NowoInvoiceKitBundle.' . $locale . '.yaml');
        $keys = [];
        $walk = static function (array $node, string $prefix) use (&$walk, &$keys): void {
            foreach ($node as $key => $value) {
                $id = $prefix . $key;
                if (is_array($value)) {
                    $walk($value, $id . '.');
                } else {
                    $keys[] = $id;
                }
            }
        };
        $walk(is_array($tree) ? $tree : [], '');
        sort($keys);

        return $keys;
    }
}
