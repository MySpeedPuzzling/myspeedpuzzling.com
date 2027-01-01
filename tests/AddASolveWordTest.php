<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The button that opens the add form says "Add a solve": behind it one can add a relaxed solve too, which has no time
 * (.claude/rules/translations.md, docs/design-system/decisions/icons-colours-words.md "Adding what you solved").
 */
final class AddASolveWordTest extends TestCase
{
    private const array OLD_NAMES = [
        'en' => '~\b(add|adds|added|adding) (a|another|your first) time\b~i',
        'cs' => '~\b(přidat|přidej|přidá|přidal/a) (další |první )?čas\b~iu',
        'de' => '~^Zeit hinzufügen$|„Zeit hinzufügen|\b(eine|weitere|erste) zeit (hinzu|ein)~iu',
        'es' => '~\b(añadir|añade|añadas|añadió) (un|otro) tiempo\b~iu',
        'fr' => '~\b(ajouter|ajoutez|ajoute|ajouté) un (autre )?temps\b~iu',
        'ja' => '~タイムを追加~u',
    ];

    /**
     * Keys that name the time => why
     */
    private const array TIME_IS_MEANT = [
        'stopwatch.finish' => 'a clock has just stopped',
        'stopwatch.puzzle.ask_hint' => 'the same',
        'stopwatch_people.party.add_my_time' => 'the same',
        'round_results.' => 'the list of times of a round',
        'participants_sheet_server.reason.' => 'a time somebody has in the round',
        'puzzle_times.sign_in' => 'the list of times of a puzzle',
        'puzzle_detail.summary.' => 'the same',
        'puzzle_detail.meta.description' => 'the same',
        'puzzle_box.next.text' => 'what is still to fill in on the form',
        'leaderboards.times.' => 'only a time gets on that board',
        'membership.benefits.items.predictions.text' => 'a prediction is compared with a time',
        'insights.line_up.empty.' => 'the estimates are made of times',
        'for_developers.' => 'an API of times',
    ];

    public function testTheButtonSaysAddASolve(): void
    {
        $found = [];

        foreach (self::OLD_NAMES as $locale => $oldName) {
            foreach (['messages', 'emails'] as $domain) {
                $messages = Yaml::parseFile(dirname(__DIR__) . "/translations/{$domain}.{$locale}.yml");
                self::assertIsArray($messages);

                foreach (self::texts($messages, '') as $key => $text) {
                    if (preg_match($oldName, $text) === 1 && array_any(array_keys(self::TIME_IS_MEANT), static fn (string $start): bool => str_starts_with($key, $start)) === false) {
                        $found[] = "{$locale} {$key}: {$text}";
                    }
                }
            }
        }

        self::assertSame([], $found, 'A relaxed solve has no time: say "Add a solve" (the six wordings: .claude/rules/translations.md), or list the key with its reason');
    }

    /**
     * @param array<mixed> $texts
     * @return iterable<string, string>
     */
    private static function texts(array $texts, string $path): iterable
    {
        foreach ($texts as $key => $text) {
            if (is_array($text)) {
                yield from self::texts($text, "{$path}{$key}.");
            } elseif (is_string($text)) {
                yield "{$path}{$key}" => $text;
            }
        }
    }
}
