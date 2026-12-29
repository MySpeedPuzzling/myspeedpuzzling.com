<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The search on a player's results reads every name of a puzzle and its brand code, folded like the typed text
 * (SearchText): PLAYER_REGULAR solved PUZZLE_1000_02 ("Puzzle 7", Czech "Kouzelná zahrada", German "Zauberhafter
 * Garten"), PUZZLE_300 ("Puzzle 11", "Kouzelna zahrada") and PUZZLE_500_01 ("Puzzle 1", brand code RB-500-001).
 */
final class PlayerSolvedPuzzlesSearchTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    /**
     * @param list<string> $expectedPuzzleIds
     */
    #[DataProvider('provideSearches')]
    public function testSearchFindsEveryNameAndTheBrandCode(string $search, array $expectedPuzzleIds): void
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], self::createClient());
        $component->setRouteLocale('en');
        $component->set('searchQuery', $search);

        $results = $component->component();
        self::assertInstanceOf(PlayerSolvedPuzzles::class, $results);
        $results->populate();

        $puzzleIds = [];

        foreach ($results->soloSolvedPuzzles as $group) {
            foreach ($group as $solvedPuzzle) {
                $puzzleIds[] = $solvedPuzzle->puzzleId;
            }
        }

        $puzzleIds = array_values(array_unique($puzzleIds));
        sort($puzzleIds);
        sort($expectedPuzzleIds);

        self::assertSame($expectedPuzzleIds, $puzzleIds);
    }

    public function testTheSearchStandsOutsideTheFiltersAndIsNotCountedAmongThem(): void
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], self::createClient());
        $component->setRouteLocale('en');
        $component->set('searchQuery', 'no such puzzle');
        $component->set('manufacturer', 'Ravensburger');
        $crawler = $component->render()->crawler();

        $field = $crawler->filter('input[type="search"][data-model="debounce(300)|searchQuery"]');
        self::assertCount(1, $field);
        self::assertSame('no such puzzle', $field->attr('value'));
        self::assertCount(0, $crawler->filter('.filter-sheet [data-model$="searchQuery"]'));
        self::assertSame('1', $crawler->filter('.filter-pill-count')->text(), 'The brand alone');
        self::assertCount(0, $crawler->filter('.result-table'));
        $empty = $crawler->filter('.result-rows-empty');
        self::assertSame('Nothing found for “no such puzzle” with this filter', $empty->filter('.nothing-here-title')->text());
        self::assertSame('resetFilters', $empty->filter('button.btn-primary')->attr('data-live-action-param'));
        self::assertSame($field->attr('id'), $empty->filter('button.nothing-here-quiet[data-action="search-field#clear"]')->attr('data-search-field-for-value'), 'Nothing found: a way to clear the search');

        // Resetting the filters keeps what was typed
        $component->call('resetFilters');
        $crawler = $component->render()->crawler();
        self::assertSame('no such puzzle', $crawler->filter('input[type="search"]')->attr('value'));
        self::assertCount(0, $crawler->filter('.filter-pill-count'));
        self::assertSame('Nothing found for “no such puzzle”', $crawler->filter('.nothing-here-title')->text());
        self::assertSame(['search-field#clear'], $crawler->filter('.result-rows-empty button')->extract(['data-action']));

        $component->set('searchQuery', '');
        self::assertGreaterThan(0, $component->render()->crawler()->filter('.result-table tr.result-row')->count());
    }

    public function testFiltersThatLeaveNothingOfferTheirReset(): void
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], self::createClient());
        $component->setRouteLocale('en');
        $component->set('piecesCountRange', '99-100');
        $empty = $component->render()->crawler()->filter('.result-rows-empty');

        self::assertSame('No puzzle fits this filter', $empty->filter('.nothing-here-title')->text());
        self::assertSame('Clear all', $empty->filter('button[data-live-action-param="resetFilters"]')->text());
        self::assertCount(1, $empty->filter('button'));

        $component->call('resetFilters');
        self::assertCount(0, $component->render()->crawler()->filter('.result-rows-empty'));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideSearches(): iterable
    {
        yield 'the main title' => ['puzzle 7', [PuzzleFixture::PUZZLE_1000_02]];
        // PUZZLE_300 ("Puzzle 11") carries the same name without accents
        yield 'the Czech name without accents' => ['KOUZELNA zahrada', [PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_300]];
        yield 'the Czech name with accents' => ['kouzelná', [PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_300]];
        yield 'the German name' => ['zauberhafter', [PuzzleFixture::PUZZLE_1000_02]];
        yield 'full-width letters' => ['Ｇａｒｔｅｎ', [PuzzleFixture::PUZZLE_1000_02]];
        yield 'the brand code' => ['rb-500', [PuzzleFixture::PUZZLE_500_01]];
        yield 'the brand' => ['TREFL', [PuzzleFixture::PUZZLE_1000_02]];
        yield 'the brand and a name' => ['tref garten', [PuzzleFixture::PUZZLE_1000_02]];
        yield 'a name and the brand' => ['zauberhafter trefl', [PuzzleFixture::PUZZLE_1000_02]];
        yield 'another brand and the name' => ['ravensburger zauberhafter', []];
        yield 'the end of the brand is no brand' => ['efl garten', []];
        yield 'words of two names' => ['zahrada zauberhafter', []];
    }
}
