<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The place of a list's filters, its count line and the fields in its sheet are the files in templates/filters/
 * (docs/design-system/filters.md "The parts"), never written again on a page: what is left stands here, and its number only falls.
 */
final class FilterPartsGuardTest extends TestCase
{
    private const string BY_HAND = '/class="[^"]*?(?<![\w-])filter-(?:place|row|row-end|count|clear|period|range|part-hint|pill-arrow)(?![\w-])/';

    private const string ONE_PAGE = 'on this page alone';

    /** @var array<string, array{int, string}> file => [how many, why] */
    private const array LEFT = [
        'components/MarketplaceListing.html.twig' => [1, 'the question above the list of events is the label of its field'],
        'components/PlayerSolvedPuzzles.html.twig' => [1, 'the speed: two selects and a number, ' . self::ONE_PAGE],
        'components/PlayerStatistics.html.twig' => [2, 'the period, the scope and the filters share one place, ' . self::ONE_PAGE],
        'components/PuzzleSearch.html.twig' => [3, 'the drawing that stands there while the list loads'],
        'insights/_filters.html.twig' => [1, 'the way to the settings in place of the choices'],
        'my_data/_own_filters.html.twig' => [1, 'its dash is grey, the one of a price is not'],
        'my_data/_toolbar.html.twig' => [2, 'the button that starts ticking stands between the count and "Clear all", ' . self::ONE_PAGE],
        'partner_finder/_filters.html.twig' => [5, 'the page has rules of its own and moves later'],
        'players/_header.html.twig' => [3, 'the choice of a country in the header of Community'],
        'puzzle_picker/_filter_bar.html.twig' => [1, 'the pills stand without a row: no count, no order'],
        'puzzle_picker/_filters.html.twig' => [1, 'a line instead of the filters that need predictions'],
    ];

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
