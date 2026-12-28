<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Spanish is one for Spain and Latin America (.claude/rules/translations.md): several people are "ustedes" or the
 * sentence does without a person, never "vosotros" and its verb forms (podéis, veis, armasteis, sois).
 * An imperative ("Esperad") is not found here - write "Esperen".
 * And the one spelling of our main word: "puzzle", never "puzle".
 */
final class SpanishUstedesTest extends TestCase
{
    private const string VOSOTROS = '~(?<![\p{L}\d_%])(?:vosotr[oa]s|vuestr[oa]s?|os|sois|\p{L}*(?:[áéa]is|[^s\P{L}]eis|teis)|\p{L}+ís)(?![\p{L}\d_%])~iu';

    /**
     * Words that only end like one of the forms
     */
    private const array OTHER_WORDS = ['país', 'parís', 'seis', 'dieciséis', 'veintiséis'];

    public function testSpanishTextsNeverSayVosotrosNorPuzle(): void
    {
        $files = glob(dirname(__DIR__) . '/translations/*.es.yml');
        self::assertIsArray($files);
        self::assertGreaterThan(3, count($files));

        $found = [];
        $otherSpelling = [];

        foreach ($files as $file) {
            $messages = Yaml::parseFile($file);
            self::assertIsArray($messages);

            foreach (self::texts($messages, basename($file, '.es.yml')) as $key => $text) {
                if (preg_match('~\bpuzle~iu', $text) === 1) {
                    $otherSpelling[] = $key;
                }

                preg_match_all(self::VOSOTROS, $text, $matches);

                foreach ($matches[0] as $word) {
                    if (!in_array(mb_strtolower($word), self::OTHER_WORDS, true)) {
                        $found[] = $key . ': ' . $word;
                    }
                }
            }
        }

        self::assertSame([], $found, 'Several people are "ustedes" in Spanish');
        self::assertSame([], $otherSpelling, 'Our Spanish texts say "puzzle", never "puzle"');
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
