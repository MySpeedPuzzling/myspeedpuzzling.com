<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * One icon has one meaning (docs/design-system/icons.md). A meaning that has moved to our own set gets a rule here: the
 * old glyph next to the words of that meaning, so a new page cannot bring it back. The words may stand on the line of
 * the glyph or on the one before or after it.
 *
 * A place that keeps an old glyph is listed with its reason. A listed place that has moved on is no failure - several
 * people work on the pages at once.
 */
final class OwnIconMeaningsTest extends TestCase
{
    private const string ORGANISER = 'organiser page, moves with the organiser and compete pages';
    private const string RATING = 'a rating of a trade or a value of an own field, yellow with a number';

    /**
     * @param array<string, string> $allowed file => why its glyph stays
     */
    #[DataProvider('provideMeanings')]
    public function testAMeaningDoesNotGetItsOldGlyphBack(string $glyph, null|string $words, array $allowed, string $instead, string $old): void
    {
        self::assertNotSame([], self::glyphLines("<p>\n" . $old . "\n</p>", $glyph, $words), 'The rule does not see the markup it is there for');

        $scanned = 0;
        $found = [];

        foreach (self::sources() as $file => $contents) {
            $scanned++;

            if (isset($allowed[$file])) {
                continue;
            }

            foreach (self::glyphLines($contents, $glyph, $words) as $line) {
                $found[] = $file . ':' . $line;
            }
        }

        self::assertGreaterThan(1000, $scanned, 'The scan found almost no files');
        self::assertSame([], $found, 'Use ' . $instead . ' - docs/design-system/icons.md');
    }

    /**
     * @return iterable<string, array{glyph: string, words: null|string, allowed: array<string, string>, instead: string, old: string}>
     */
    public static function provideMeanings(): iterable
    {
        yield 'Unboxed is the crossed picture, not a crossed eye (hidden) and not a box (your copy)' => [
            'glyph' => '~\bbi-(?:eye-slash|box(?:-seam)?)(?![-\w])|\'(?:eye-slash|box-seam)\'~',
            'words' => '~unboxed~i',
            'allowed' => [
                'templates/event_manage/_round_puzzle.html.twig' => self::ORGANISER,
                'templates/event_wizard/_review_rounds.html.twig' => self::ORGANISER,
                'templates/event_wizard/puzzles.html.twig' => self::ORGANISER,
                'templates/methodology/index.html.twig' => 'how much a puzzle needs its box, a trait of the puzzle',
            ],
            'instead' => "own_icon('unboxed')",
            'old' => '<i class="bi bi-eye-slash"></i> {{ \'unboxed\'|trans }}',
        ];

        yield 'A personal best is the lightning, a fastest time the cup - no star (favourite player), no trophy glyph' => [
            'glyph' => '~\b(?:bi|ci)-(?:star|trophy)(?!s)~',
            'words' => '~personal_?best|is_?best|my_?best|own_best|best_leads|practice\.best|fastest|gap_?to_?(?:best|leader)|puzzle_?record|beat_?my_?record~i',
            'allowed' => [],
            'instead' => "own_icon('best') or own_icon('place')",
            'old' => '{% if row.isBest %}<i class="bi bi-star-fill text-warning"></i>{% endif %}',
        ];

        yield 'The star is a favourite player and is drawn by our own set - a rating keeps its yellow star' => [
            'glyph' => '~\b(?:bi|ci)-star(?!s)~',
            'words' => null,
            'allowed' => [
                'templates/rating/_rate_transaction_form.html.twig' => self::RATING,
                'templates/rating/_rating_stars.html.twig' => self::RATING,
                'templates/marketplace/_listing_card.html.twig' => self::RATING,
                'templates/messaging/_conversation_list_item.html.twig' => self::RATING,
                'templates/messaging/_system_message_bubble.html.twig' => self::RATING,
                'templates/notifications/_event.html.twig' => self::RATING,
                'templates/my_fields/_inputs.html.twig' => self::RATING,
                'templates/players/_card.html.twig' => 'the player card changes as a whole in a part of its own',
                'templates/collections/_make_default_button.html.twig' => 'the default list: choices to be drawn',
                'templates/gallery/manage.html.twig' => 'the cover photo: choices to be drawn',
                'templates/methodology/index.html.twig' => 'how first tries count in the rating: choices to be drawn',
                'templates/onboarding/getting_started.html.twig' => 'membership: moves with the gem',
            ],
            'instead' => "own_icon('fav')",
            'old' => '<i class="ci-star-filled text-warning me-1"></i>',
        ];

        yield 'The lightning is a personal best and is drawn by our own set - never speed, power or XP' => [
            'glyph' => '~\b(?:bi|ci)-lightning~',
            'words' => null,
            'allowed' => [
                'templates/home_feed/cards/beat.html.twig' => 'how much faster somebody else was: no icon of the set says it, choices to be drawn',
                'templates/guides/_guide_base.html.twig' => 'a guide about getting faster: choices to be drawn',
                'templates/methodology/index.html.twig' => 'a large picture for the MSP Rating: choices to be drawn',
                'templates/puzzle-tracker-app.html.twig' => 'a large picture for people who like speed: choices to be drawn',
            ],
            'instead' => "own_icon('best'), nothing beside XP",
            'old' => '<i class="bi bi-lightning-charge-fill"></i> 120 XP',
        ];

        yield 'A 1 in a circle was the fastest time in one place and the 1st try in another' => [
            'glyph' => '~\b1-circle\b~',
            'words' => null,
            'allowed' => [],
            'instead' => "own_icon('place') or own_icon('first')",
            'old' => '<i class="bi bi-1-circle"></i>',
        ];

        yield 'The target is the 1st try' => [
            'glyph' => '~\bbi-bullseye\b~',
            'words' => null,
            'allowed' => [
                'templates/puzzle/_difficulty_section.html.twig' => 'how predictable a puzzle is: choices to be drawn',
                'templates/methodology/index.html.twig' => 'how predictable a puzzle is: choices to be drawn',
                'templates/online_rounds/control.html.twig' => self::ORGANISER,
                'templates/online_rounds/review.html.twig' => self::ORGANISER,
            ],
            'instead' => "own_icon('first')",
            'old' => '<i class="bi bi-bullseye"></i>',
        ];
    }

    /**
     * @return list<int>
     */
    private static function glyphLines(string $contents, string $glyph, null|string $words): array
    {
        if (preg_match($glyph, $contents) !== 1) {
            return [];
        }

        $lines = explode("\n", $contents);
        $found = [];

        foreach ($lines as $index => $line) {
            if (preg_match($glyph, $line) !== 1) {
                continue;
            }

            if ($words === null || preg_match($words, implode("\n", array_slice($lines, max(0, $index - 1), $index === 0 ? 2 : 3))) === 1) {
                $found[] = $index + 1;
            }
        }

        return $found;
    }

    /**
     * Templates, scripts and the PHP that names an icon - not the icon font's own style sheets.
     *
     * @return iterable<string, string>
     */
    private static function sources(): iterable
    {
        $root = dirname(__DIR__);
        $files = new Finder()->files()->in([$root . '/templates', $root . '/assets', $root . '/src'])->name(['*.twig', '*.js', '*.php'])->notPath('icons/');

        foreach ($files as $file) {
            yield substr($file->getPathname(), strlen($root) + 1) => $file->getContents();
        }
    }
}
