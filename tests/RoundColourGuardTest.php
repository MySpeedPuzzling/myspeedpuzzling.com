<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A round's colour is a small mark before the round's name (event_parts/_round_name.html.twig, _round_dot.html.twig), never a
 * ground for words: a solid box in any colour an organiser picks shouted over the page. So every file that paints with a
 * round's colour stands here with its reason (docs/design-system/decisions/puzzles-and-results.md "A round's colour").
 */
final class RoundColourGuardTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    private const string DOT = 'the dot itself, nothing is written on it';
    private const string SQUARE = 'the small square before dark words on the pages of online events and the Results desk, until March 2027 (docs/TODO.md)';
    private const string SHEET = 'the participants sheet: a small mark before dark words';

    /** @var array<string, array{int, string}> file => [how many lines, why] */
    private const array PAINTS_WITH_IT = [
        'assets/controllers/advance_qualified_controller.js' => [2, 'the dot on the Results page, and on the Results desk ' . self::SQUARE],
        'assets/controllers/participants_sheet_controller.js' => [1, self::SHEET],
        'assets/participants_sheet/views/people_view.js' => [2, self::SHEET],
        'assets/participants_sheet/views/person_editor.js' => [1, self::SHEET],
        'assets/participants_sheet/views/round_cards_view.js' => [1, self::SHEET],
        'assets/participants_sheet/views/solo_round_view.js' => [1, self::SHEET],
        'assets/participants_sheet/views/team_round_view.js' => [1, self::SHEET],
        'assets/displays/render.js' => [1, 'a display on a wall, as it is until March 2027 (docs/TODO.md)'],
        'assets/styles/_organizer.scss' => [1, self::SQUARE],
        'templates/competition/_round_badge_field.html.twig' => [1, 'the dot of the preview in the round\'s form'],
        'templates/event_manage/_round_name.html.twig' => [1, self::SQUARE],
        'templates/event_parts/_round_dot.html.twig' => [1, self::DOT],
        'templates/online_rounds/_timing_round.html.twig' => [1, self::SQUARE],
    ];

    public function testARoundsColourIsNoGroundForWords(): void
    {
        $found = [];

        foreach (new Finder()->files()->in([self::ROOT . '/templates', self::ROOT . '/assets'])->name(['*.twig', '*.js', '*.scss'])->sortByName() as $file) {
            $count = count(array_filter(explode("\n", $file->getContents()), self::paints(...)));

            if ($count > 0) {
                $found[str_replace(self::ROOT . '/', '', $file->getPathname())] = $count;
            }
        }

        $allowed = array_map(static fn (array $place): int => $place[0], self::PAINTS_WITH_IT);

        self::assertSame([], array_diff_assoc($found, $allowed), 'A round is a dot of its colour and dark words: event_parts/_round_name.html.twig where it is a heading, _round_dot.html.twig in a list. A mark without words on it stands in PAINTS_WITH_IT with its reason.');
        self::assertSame([], array_diff_assoc($allowed, $found), 'Not there any more: correct PAINTS_WITH_IT.');
    }

    public function testNoPageWritesInTheColourMadeForThatGround(): void
    {
        $writes = [];

        foreach (new Finder()->files()->in(self::ROOT . '/templates')->name('*.twig')->contains('/\bround\w*\.textColor\b/') as $file) {
            $writes[] = $file->getRelativePathname();
        }

        self::assertSame([], $writes, 'Black or white picked for the round\'s colour as a ground.');
    }

    #[DataProvider('lines')]
    public function testWhatPaintsWithARoundsColour(bool $expected, string $line): void
    {
        self::assertSame($expected, self::paints($line));
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function lines(): iterable
    {
        yield 'the old box' => [true, '<span class="badge" style="background-color: {{ round.color }}; color: {{ round.textColor }};">'];
        yield 'another round of the page' => [true, '<b style="background: {{ next_round.color }}">'];
        yield 'an item\'s round' => [true, '<td bgcolor="{{ item.round.color }}">'];
        yield 'handed to the styles' => [true, '<span style="--round-color: {{ colour }}">'];
        yield 'in a script' => [true, 'badge.style.backgroundColor = round.color;'];
        yield 'in a template of a script' => [true, '`<i style="background-color:${escapeHtml(safeColor(round.color))}">`'];
        yield 'in the styles' => [true, 'background: var(--round-color);'];
        yield 'only its name' => [false, '<span class="round-name">{{ round.name }}</span>'];
        yield 'another colour' => [false, 'background-color: {{ look.color.hex }};'];
        yield 'words about it' => [false, '// The background of a round button has the colour of the page'];
    }

    private static function paints(string $line): bool
    {
        // A comment, not `//` inside an address
        if (preg_match('#^\s*(//|\*|/\*|\{\#)#', $line) === 1) {
            return false;
        }

        return preg_match('/--round-color\s*:|var\(--round-color\)/', $line) === 1
            || (preg_match('/background(?:-color|Color)?["\']?\s*[:=,]|bgcolor=/i', $line) === 1
                && preg_match('/\bround\??\.(?:color|badge)|\w+_round\.color|\bround_badge_preview\.background|\w+Round\??\.color/', $line) === 1);
    }
}
