<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The place of a list's filters, its count line, the fields in its sheet and the rows of always visible choices are the files in templates/filters/
 * (docs/design-system/filters.md "The parts"), never written again on a page: what is left stands here, and its number only falls.
 */
final class FilterPartsGuardTest extends TestCase
{
    private const string BY_HAND = '/class="[^"]*?(?<![\w-])filter-(?:place|row|row-end|count|clear|period|range|part-hint|pill-arrow|bar|pills)(?![\w-])/';

    private const string ONE_PAGE = 'on this page alone';

    /** @var array<string, array{int, string}> file => [how many, why] */
    private const array LEFT = [
        '_registration_rounds_choice.html.twig' => [1, 'the places above the rounds of a registration'],
        'components/MarketplaceListing.html.twig' => [1, 'the question above the list of events is the label of its field'],
        'components/PlayerSolvedPuzzles.html.twig' => [1, 'the speed: two selects and a number, ' . self::ONE_PAGE],
        'components/PlayerStatistics.html.twig' => [2, 'the period, the scope and the filters share one place, ' . self::ONE_PAGE],
        'components/PuzzleSearch.html.twig' => [4, 'the drawing that stands there while the list loads'],
        'events/archive.html.twig' => [1, 'the years are a list, ' . self::ONE_PAGE],
        'insights/_filters.html.twig' => [1, 'the way to the settings in place of the choices'],
        'league_manage/puzzles.html.twig' => [1, 'the organisers\' own toolbar'],
        'league_manage/teams.html.twig' => [1, 'the organisers\' own toolbar'],
        'my_data/_toolbar.html.twig' => [2, 'the button that starts ticking stands between the count and "Clear all", ' . self::ONE_PAGE],
        'partner_finder/_filters.html.twig' => [5, 'the page has rules of its own and moves later'],
        'players/_header.html.twig' => [3, 'the choice of a country in the header of Community, its arrow'],
        'puzzle_picker/_filter_bar.html.twig' => [1, 'the pills stand without a row: no count, no order'],
        'puzzle_picker/_filters.html.twig' => [1, 'a line instead of the filters that need predictions'],
        'records/index.html.twig' => [1, 'the one row with a field in it, any other number of pieces'],
    ];

    private const string PLAIN_PAGE = 'a page of its own for every filter: comes next (docs/TODO.md)';

    /** @var array<string, string> a sheet without "Remember my filters" => why */
    private const array REMEMBERS_NOTHING = [
        'achievement_detail.html.twig' => 'the holders of one achievement',
        'comparison/_filters.html.twig' => 'what is compared is another thing each time',
        'components/Chart/PlayerAverageTimeChart.html.twig' => 'a chart on anybody\'s profile',
        'components/Players/Directory.html.twig' => self::PLAIN_PAGE,
        'data_import/_list_filters.html.twig' => 'one import, a work list that opens whole',
        'my_data/_toolbar.html.twig' => 'a work list that opens whole',
        'partner_finder/_filters.html.twig' => 'the people of one event',
        'player_statistics/_filters.html.twig' => 'the statistics of any player',
        'puzzle_picker/_filters.html.twig' => 'Jan\'s decision: the plain address sets everything back (docs/features/puzzle-picker/README.md)',
        'puzzles_needing_improvement.html.twig' => 'a work list that opens whole',
        'records/index.html.twig' => self::PLAIN_PAGE,
        'xp_leaderboard.html.twig' => self::PLAIN_PAGE,
    ];

    /**
     * Jan's pick is for every list with filters (docs/design-system/filters.md "Remember my filters")
     */
    public function testEverySheetOfFiltersCanBeRememberedOrSaysWhyNot(): void
    {
        $without = [];
        $with = 0;

        foreach (new Finder()->files()->in(dirname(__DIR__) . '/templates')->name('*.html.twig')->contains("include('filters/_sheet.html.twig'") as $file) {
            if (str_contains($file->getContents(), "include('filters/_remember.html.twig'")) {
                $with++;
            } else {
                $without[] = $file->getRelativePathname();
            }
        }

        self::assertGreaterThan(5, $with);
        self::assertEqualsCanonicalizing(array_keys(self::REMEMBERS_NOTHING), $without, 'The sheet ends with filters/_remember.html.twig, or the reason why not stands in REMEMBERS_NOTHING.');
    }

    public function testNoPageWritesThePartsOfItsFiltersByHand(): void
    {
        $found = [];
        $root = dirname(__DIR__) . '/templates/';

        foreach (new Finder()->files()->in($root)->notPath('#^filters/#')->name('*.html.twig')->sortByName() as $file) {
            $count = (int) preg_match_all(self::BY_HAND, (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents()));

            if ($count > 0) {
                $found[$file->getRelativePathname()] = $count;
            }
        }

        $left = array_map(static fn (array $entry): int => $entry[0], self::LEFT);

        self::assertSame([], array_diff_assoc($found, $left), 'Filters written by hand: include the parts of templates/filters/ (docs/design-system/filters.md). When fewer are left, lower the number in LEFT.');
        self::assertSame([], array_diff_key($left, $found), 'Not there any more: take it off LEFT.');
    }
}
