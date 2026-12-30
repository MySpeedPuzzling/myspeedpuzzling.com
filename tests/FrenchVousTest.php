<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * French says "vous" (.claude/rules/translations.md): no tu, toi, ton, ta, tes, te or t' in a French text.
 * A sentence with only an imperative ("Réessaie") is not found here - write "Réessayez".
 */
final class FrenchVousTest extends TestCase
{
    private const string TU = '~(?<![\p{L}\d_%])(?:tu|toi|ton|ta|tes|te)(?![\p{L}\d_%])|(?<!\p{L})t[\'’](?=\p{L})~iu';

    private const string VERB_ALONE = '~(?<![\p{L}])(?:réessaie|vérifie|recharge|ajoute|ouvre|connecte-toi|agrandis|élargis)(?![\p{L}])~iu';

    /**
     * Starts of keys that may still say "tu" => why
     */
    private const array LEFT_OUT = [
        'messages.recap_prediction.' => 'predictions say "tu" to one player (RecapTextsTest, Jan 2026-12-14)',
        'messages.insights.estimate.' => 'the same',
        'messages.added_time_recap.' => 'the same',
        'messages.puzzle_intelligence.prediction.' => 'the same',
        'messages.online_timelapse.notification.' => 'the texts of online competitions are decided together, later',
    ];

    public function testFrenchTextsSayVous(): void
    {
        $files = glob(dirname(__DIR__) . '/translations/*.fr.yml');
        self::assertIsArray($files);
        self::assertGreaterThan(3, count($files));

        $found = [];
        $leftOutUsed = [];

        foreach ($files as $file) {
            $messages = Yaml::parseFile($file);
            self::assertIsArray($messages);

            foreach (self::texts($messages, basename($file, '.fr.yml')) as $key => $text) {
                if (preg_match(self::TU, $text) !== 1) {
                    continue;
                }

                foreach (array_keys(self::LEFT_OUT) as $start) {
                    if (str_starts_with($key, $start)) {
                        $leftOutUsed[$start] = true;

                        continue 2;
                    }
                }

                $found[] = $key . ': ' . $text;
            }
        }

        self::assertSame([], $found, 'French says "vous"');
        self::assertSame([], array_diff(array_keys(self::LEFT_OUT), array_keys($leftOutUsed)), 'An exception nothing needs any more: take it out');
    }

    /**
     * The apps' own texts. Here a verb alone is looked for too: the lines are few, and "Réessaie" was in most of them
     */
    public function testTheAppsSayVousToo(): void
    {
        $root = dirname(__DIR__);
        $files = [
            ...(glob($root . '/ios/*/fr.lproj/*.strings*') ?: []),
            ...(glob($root . '/android/app/src/main/res/values-fr/*.xml') ?: []),
        ];
        self::assertGreaterThan(6, count($files));

        $found = [];

        foreach ($files as $file) {
            foreach (explode("\n", (string) file_get_contents($file)) as $line) {
                // The text only: iOS "key" = "text", Android <string name="key">text</string>
                $text = preg_replace('~^\s*"[^"]*"\s*=\s*|<[^>]*>~', '', $line);

                if (preg_match(self::TU, (string) $text) === 1 || preg_match(self::VERB_ALONE, (string) $text) === 1) {
                    $found[] = basename(dirname($file)) . '/' . basename($file) . ': ' . trim($line);
                }
            }
        }

        self::assertSame([], $found, 'French says "vous"');
    }

    /**
     * @param array<mixed> $messages
     *
     * @return iterable<string, string>
     */
    private static function texts(array $messages, string $parent): iterable
    {
        foreach ($messages as $name => $value) {
            $key = $parent . '.' . $name;

            if (is_array($value)) {
                yield from self::texts($value, $key);
            } elseif (is_string($value)) {
                yield $key => $value;
            }
        }
    }
}
