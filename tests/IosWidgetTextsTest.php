<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every text key the iPhone's widgets ask for exists in every language, with the kind of value it is given: a key with a
 * number in it is another key for `\(pieces)` (`%lld`) than for `\(WidgetFormat.number(pieces))` (`%@`). Asked for with the
 * wrong one the widget shows the raw key, in every language and without any warning - "widget.fastest_piec…" stood in the
 * small "Community today" widget of app 1.5.0.
 */
final class IosWidgetTextsTest extends TestCase
{
    private const string WIDGETS = __DIR__ . '/../ios/MySpeedPuzzlingWidget';

    /** The starts of the widgets' own keys - other dotted words in the code are names of Apple's symbols */
    private const string KEY = '~"((?:widget|stats|following|quickadd)\.[a-z_.]+)((?:\s+\\\\(\((?:[^()]|(?3))*\)))*)"~';

    /**
     * @return iterable<string, array{string}>
     */
    public static function languages(): iterable
    {
        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $language) {
            yield $language => [$language];
        }
    }

    #[DataProvider('languages')]
    public function testEveryKeyOfTheWidgetsHasItsText(string $language): void
    {
        $asked = self::askedKeys();
        self::assertGreaterThan(40, count($asked));
        self::assertArrayHasKey('widget.fastest_pieces %@', $asked);
        self::assertArrayHasKey('stats.solved %lld', $asked);

        $missing = array_diff_key($asked, self::texts($language));

        self::assertSame([], $missing, "The widget would show these keys as they stand ({$language}).");
    }

    /**
     * @return array<string, string> key as SwiftUI looks it up => the file that asks
     */
    private static function askedKeys(): array
    {
        $files = glob(self::WIDGETS . '/*.swift');
        self::assertIsArray($files);

        $keys = [];

        foreach ($files as $file) {
            preg_match_all(self::KEY, (string) file_get_contents($file), $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                $values = preg_match_all('~\s+\\\\(\((?:[^()]|(?1))*\))~', $match[2] ?? '', $found) > 0 ? $found[1] : [];
                $specifiers = array_map(
                    static fn (string $value): string => str_starts_with($value, '(WidgetFormat.') ? ' %@' : ' %lld',
                    $values,
                );
                $keys[$match[1] . implode('', $specifiers)] = basename($file);
            }
        }

        return $keys;
    }

    /**
     * @return array<string, true>
     */
    private static function texts(string $language): array
    {
        $directory = self::WIDGETS . "/{$language}.lproj";
        preg_match_all('~^"([^"]+)" = ~m', (string) file_get_contents($directory . '/Localizable.strings'), $plain);
        preg_match_all('~<key>([^<]+)</key>~', (string) file_get_contents($directory . '/Localizable.stringsdict'), $plurals);

        return array_fill_keys([...$plain[1], ...$plurals[1]], true);
    }
}
