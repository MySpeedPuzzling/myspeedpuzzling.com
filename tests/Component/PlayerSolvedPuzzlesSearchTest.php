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
        self::assertCount(0, $crawler->filter('.dropdown-menu.filters [data-model$="searchQuery"]'));
        self::assertSame('1', $crawler->filter('#filtersDropdown sup')->text(), 'The brand alone');
        self::assertCount(0, $crawler->filter('.result-table'));
        self::assertSame($field->attr('id'), $crawler->filter('.result-rows-empty button[data-action="search-field#clear"]')->attr('data-search-field-for-value'), 'Nothing found: a way to clear the search');
        self::assertStringContainsString('No puzzle found', $crawler->filter('.result-rows-empty')->text());

        // Resetting the filters keeps what was typed
        $component->call('resetFilters');
        $crawler = $component->render()->crawler();
        self::assertSame('no such puzzle', $crawler->filter('input[type="search"]')->attr('value'));
        self::assertCount(0, $crawler->filter('#filtersDropdown sup'));

        $component->set('searchQuery', '');
        self::assertGreaterThan(0, $component->render()->crawler()->filter('.result-table tr.result-row')->count());
    }

    public function testFiltersThatLeaveNothingOfferTheirReset(): void
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], self::createClient());
        $component->setRouteLocale('en');
        $component->set('manufacturer', 'No such brand');
        $empty = $component->render()->crawler()->filter('.result-rows-empty');

        self::assertStringContainsString('No puzzle found', $empty->text());
        self::assertSame('Reset filters', $empty->filter('button[data-live-action-param="resetFilters"]')->text());
        self::assertCount(1, $empty->filter('button'));

        $component->call('resetFilters');
        self::assertCount(0, $component->render()->crawler()->filter('.result-rows-empty'));
    }

    /**
     * Filters that hide every result are not a player without one: the filters stay, never "Your solved puzzles will be here"
     */
    public function testASearchThatHidesEverythingKeepsTheFilters(): void
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], self::createClient());
        $component->setRouteLocale('en');
        $component->set('searchQuery', 'no puzzle has this name');

        $crawler = $component->render()->crawler();

        self::assertCount(1, $crawler->filter('#filtersDropdown'));
        self::assertCount(1, $crawler->filter('.puzzle-category-types'));
        self::assertSame('No puzzles match the specified filters', trim($crawler->filter('.result-rows td')->text()));
        self::assertCount(0, $crawler->filter('.nothing-here'));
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
        yield 'words of two names' => ['zahrada zauberhafter', []];
    }
}
