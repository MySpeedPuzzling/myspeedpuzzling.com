<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Contracts\Translation\TranslatorTrait;

/**
 * Five and more are "puzzlí" in Czech, never "5 puzzle". Every Czech message of translations/ that names puzzles is
 * rendered with 5, also in the place of every other placeholder (%number%, %total%, … carry the same count formatted).
 * Fix a message with the forms for 1, 2-4 and 5+ - they need the number itself as %count%, a formatted one ("1 234")
 * chooses no form - or word it without a form ("Naskenovaná puzzle: %count%").
 */
final class CzechPuzzleCountTest extends TestCase
{
    private const string FIVE_PUZZLE = '~(?<![\p{L}\d.,:])5 (?:\p{L}+[ýí]ch )?puzzle(?!\p{L})~u';

    public function testFiveAndMoreAreNeverPuzzle(): void
    {
        $translator = new class {
            use TranslatorTrait;
        };
        $files = glob(__DIR__ . '/../translations/*.cs.yml');
        self::assertNotEmpty($files);

        $checked = 0;
        $wrong = [];

        foreach ($files as $file) {
            $domain = basename($file, '.cs.yml');

            foreach (new YamlFileLoader()->load($file, 'cs', $domain)->all($domain) as $key => $message) {
                if (is_string($message) === false || str_contains($message, 'puzzle') === false) {
                    continue;
                }

                preg_match_all('~%\w+%~', $message, $placeholders);
                $parameters = array_fill_keys($placeholders[0], '5');
                $text = str_replace("\u{00A0}", ' ', strip_tags($translator->trans($message, ['%count%' => 5, '%nth%' => '5.'] + $parameters, null, 'cs')));
                $checked++;

                if (preg_match(self::FIVE_PUZZLE, $text) === 1) {
                    $wrong[] = sprintf('%s:%s "%s"', $domain, $key, $text);
                }
            }
        }

        self::assertGreaterThan(1000, $checked, 'the Czech messages were not read');
        self::assertSame([], $wrong, '"5 puzzle" must be "5 puzzlí"');
    }

    public function testTheRuleKnowsWrongFromRight(): void
    {
        foreach (['5 puzzle', 'Zobrazit všech 5 puzzle', '5 složených puzzle ve sbírce', '(5 puzzle)'] as $text) {
            self::assertSame(1, preg_match(self::FIVE_PUZZLE, $text), $text);
        }

        foreach (['5 puzzlí', '5. puzzle dne', 'na 5 puzzlích', '5 týmů nemá puzzle', '1:05 puzzle', '15 puzzlerů'] as $text) {
            self::assertSame(0, preg_match(self::FIVE_PUZZLE, $text), $text);
        }
    }
}
