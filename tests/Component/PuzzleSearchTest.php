<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Component\PuzzleSearch;
use SpeedPuzzling\Web\Query\GetRanking;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The puzzle database's "My list" filter: who gets which lists, and what it costs.
 */
final class PuzzleSearchTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use QueryCountAssertions;

    private const string NATIVE_IOS_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1200; Hotwire Native iOS; bridge-components: []';

    /**
     * @param array<string, mixed> $data
     */
    private function search(KernelBrowser $client, null|string $playerId, array $data = []): TestLiveComponent
    {
        if ($playerId !== null) {
            TestingLogin::asPlayer($client, $playerId);
        }

        $component = $this->createLiveComponent('PuzzleSearch', $data, $client);
        $component->setRouteLocale('en');

        return $component;
    }

    public function testGuestHasNoListFilterAndCannotForceOne(): void
    {
        $client = self::createClient();
        $component = $this->search($client, null, ['list' => 'wishlist']);

        $crawler = new Crawler($component->render()->toString());

        self::assertCount(0, $crawler->filter('#puzzle-search-list'));
        self::assertNull($this->listOf($component));
    }

    public function testNonMemberGetsTheFreeListsOnly(): void
    {
        $client = self::createClient();
        $component = $this->search($client, PlayerFixture::PLAYER_REGULAR, ['list' => 'sell-swap']);

        $crawler = new Crawler($component->render()->toString());

        self::assertSame(['library', 'wishlist', 'unsolved', 'solved'], $this->optionValues($crawler));
        self::assertCount(0, $crawler->filter('#puzzle-search-list optgroup'));
        self::assertNull($this->listOf($component), 'A member list is stripped for a non-member');

        // His own custom collection is a member feature too
        $component = $this->search($client, PlayerFixture::PLAYER_REGULAR, ['list' => 'collection:' . CollectionFixture::COLLECTION_PRIVATE]);
        $component->render();
        self::assertNull($this->listOf($component));
    }

    public function testMemberGetsAllListsAndResultsAreFiltered(): void
    {
        $client = self::createClient();
        $list = 'collection:' . CollectionFixture::COLLECTION_STRIPE_TREFL;
        $component = $this->search($client, PlayerFixture::PLAYER_WITH_STRIPE, ['list' => $list]);

        // Filtered states load on the (deferred) live re-render, like in the browser
        $crawler = new Crawler($component->refresh()->render()->toString());

        self::assertSame([
            'library', 'wishlist', 'unsolved', 'solved',
            'collection:' . CollectionFixture::COLLECTION_STRIPE_TREFL,
            'collection:' . CollectionFixture::COLLECTION_PUBLIC,
            'borrowed', 'lent', 'sell-swap',
        ], $this->optionValues($crawler));
        self::assertSame($list, $crawler->filter('#puzzle-search-list option[selected]')->attr('value'));

        // Rows and their number fade together while the next answer is on its way, the filters do not
        self::assertCount(3, $crawler->filter('.ls-list [id^="puzzle-list-item-"]'));
        self::assertSame('3 puzzles', $crawler->filter('#puzzle-search-count.ls-list[role="status"]')->text());
        self::assertCount(0, $crawler->filter('.ls-list .puzzle-search, .ls-list .ls-list'));
        self::assertCount(1, $crawler->filter('#puzzle-list-item-' . PuzzleFixture::PUZZLE_1000_04));
        self::assertCount(0, $crawler->filter('#puzzle-list-item-' . PuzzleFixture::PUZZLE_500_01));
    }

    public function testMemberFiltersNotRatedYet(): void
    {
        $client = self::createClient();
        $component = $this->search($client, PlayerFixture::PLAYER_WITH_STRIPE, ['difficultyTiers' => ['0'], 'search' => 'Puzzle']);

        $crawler = new Crawler($component->refresh()->render()->toString());

        self::assertNotNull($crawler->filter('#difficulty-0')->attr('checked'));
        self::assertSame('/difficulty-icons-sprite.svg#diff-unknown', $crawler->filter('label[for="difficulty-0"] use')->attr('href'));
        self::assertCount(1, $crawler->filter('#puzzle-list-item-' . PuzzleFixture::PUZZLE_9000));
    }

    public function testSomebodyElsesCollectionIsDropped(): void
    {
        $client = self::createClient();
        $component = $this->search($client, PlayerFixture::PLAYER_WITH_STRIPE, ['list' => 'collection:' . CollectionFixture::COLLECTION_FAVORITES]);

        $component->render();

        self::assertNull($this->listOf($component));
    }

    public function testSignedInPlayerSeesTheirBestTimeWithoutBeingRanked(): void
    {
        $client = self::createClient();
        $component = $this->search($client, PlayerFixture::PLAYER_REGULAR, ['search' => 'Puzzle']);
        $component->render();

        $this->startCountingQueries($client);
        $crawler = new Crawler($component->refresh()->render()->toString());

        // The same times the cards used to take from the player's ranking
        $ranking = self::getContainer()->get(GetRanking::class)->allForPlayer(PlayerFixture::PLAYER_REGULAR);
        self::assertArrayHasKey(PuzzleFixture::PUZZLE_500_01, $ranking, 'Premise: John solved Puzzle 1');

        $myTime = $crawler->filter('#puzzle-list-item-' . PuzzleFixture::PUZZLE_500_01 . ' .puzzle-times-info');
        self::assertCount(1, $myTime->filter('.puzzle-row-fact-mine'));
        self::assertStringContainsString('You ' . (new PuzzlingTimeFormatter())->plainTime($ranking[PuzzleFixture::PUZZLE_500_01]->time), $myTime->text());

        self::assertSame([], array_values(array_filter(
            $this->executedSql($client),
            static fn (string $sql): bool => str_contains($sql, 'PlayerPuzzles'),
        )), 'A best time needs no rank against everybody on every puzzle John ever solved');
    }

    public function testListCostsNoExtraQueriesAndGuestsPayNothing(): void
    {
        $client = self::createClient();

        // A search (non-default, so no shared cache) with and without a list, same member
        $withoutList = $this->queriesOf($client, PlayerFixture::PLAYER_WITH_STRIPE, ['search' => 'puzzle']);
        $withList = $this->queriesOf($client, PlayerFixture::PLAYER_WITH_STRIPE, ['search' => 'puzzle', 'list' => 'sell-swap']);
        self::assertCount(count($withoutList), $withList, 'The list is part of the search queries, nothing on top');

        // Result size does not matter: 3 results cost what 7 do
        $narrow = $this->queriesOf($client, PlayerFixture::PLAYER_WITH_STRIPE, ['list' => 'collection:' . CollectionFixture::COLLECTION_STRIPE_TREFL]);
        $wide = $this->queriesOf($client, PlayerFixture::PLAYER_WITH_STRIPE, ['list' => 'sell-swap']);
        self::assertCount(count($wide), $narrow);

        // Guests and non-members never look up collections
        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            self::ensureKernelShutdown();
            $client = self::createClient();
            foreach ($this->queriesOf($client, $viewer, ['search' => 'puzzle', 'list' => 'wishlist']) as $sql) {
                self::assertDoesNotMatchRegularExpression('/FROM collection\s+JOIN player owner/', $sql, 'GetPlayerCollections ran');
            }
        }
    }

    /**
     * SQL of one live re-render (the request that loads a filtered page).
     *
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function queriesOf(KernelBrowser $client, null|string $playerId, array $data): array
    {
        $component = $this->search($client, $playerId, $data);
        $component->render();

        $this->startCountingQueries($client);
        $component->refresh();

        return $this->executedSql($client);
    }

    public function testChipFiltersByExactPieceCountAndFillsTheBounds(): void
    {
        $client = self::createClient();
        $component = $this->search($client, null);
        $component->set('pieces', '300');

        $puzzleSearch = $this->puzzleSearchOf($component);
        self::assertSame(300, $puzzleSearch->piecesMin);
        self::assertSame(300, $puzzleSearch->piecesMax);
        self::assertNotSame([], $puzzleSearch->puzzles);

        foreach ($puzzleSearch->puzzles as $puzzle) {
            self::assertSame(300, $puzzle->piecesCount);
        }
    }

    public function testTypedBoundsComposeTheFilter(): void
    {
        $client = self::createClient();
        $component = $this->search($client, null);

        $component->set('piecesMin', 1500);
        $puzzleSearch = $this->puzzleSearchOf($component);
        self::assertSame('1500-', $puzzleSearch->pieces);
        self::assertNotSame([], $puzzleSearch->puzzles);

        foreach ($puzzleSearch->puzzles as $puzzle) {
            self::assertGreaterThanOrEqual(1500, $puzzle->piecesCount);
        }

        // "From" above "to" is put in order rather than matching nothing
        $component->set('piecesMax', 1000);
        $puzzleSearch = $this->puzzleSearchOf($component);
        self::assertSame('1000-1500', $puzzleSearch->pieces);
        self::assertSame(1000, $puzzleSearch->piecesMin);
        self::assertSame(1500, $puzzleSearch->piecesMax);

        $component->set('piecesMin', null);
        $component->set('piecesMax', null);
        self::assertNull($this->puzzleSearchOf($component)->pieces);
    }

    public function testNothingFoundFadesLikeTheRows(): void
    {
        $component = $this->createLiveComponent('PuzzleSearch', ['search' => 'no puzzle is called this'], self::createClient());
        $component->setRouteLocale('en');

        self::assertCount(1, $component->render()->crawler()->filter('.ls-list .nothing-here'));
    }

    public function testLegacyBucketLinkKeepsFiltering(): void
    {
        $client = self::createClient();
        $component = $this->search($client, null, ['pieces' => '1001+']);
        $component->refresh();

        $puzzleSearch = $this->puzzleSearchOf($component);
        self::assertSame('1001-', $puzzleSearch->pieces);
        self::assertSame(1001, $puzzleSearch->piecesMin);
        self::assertNull($puzzleSearch->piecesMax);

        foreach ($puzzleSearch->puzzles as $puzzle) {
            self::assertGreaterThan(1000, $puzzle->piecesCount);
        }
    }

    public function testATypedTermIsOrderedByBestMatchUntilAnotherSortIsPicked(): void
    {
        $client = self::createClient();
        $component = $this->search($client, null, ['search' => 'puzzle 1']);
        $crawler = new Crawler($component->refresh()->render()->toString());

        // The whole name "Puzzle 1" before "Puzzle 10".."Puzzle 19", whatever their solves
        self::assertSame('best-match', $this->activeSort($crawler));
        self::assertSame('puzzle-list-item-' . PuzzleFixture::PUZZLE_500_01, $crawler->filter('[id^="puzzle-list-item-"]')->first()->attr('id'));
        self::assertNull($this->puzzleSearchOf($component)->sortBy, 'Nothing picked - the URL carries no sort');

        $component->call('changeSortBy', ['sort' => 'a-z']);
        self::assertSame('a-z', $this->activeSort(new Crawler($component->render()->toString())));

        // The pick stays when the term goes, and "Best match" is no longer offered
        $component->set('search', '');
        $crawler = new Crawler($component->render()->toString());
        self::assertSame('a-z', $this->activeSort($crawler));
        self::assertCount(0, $crawler->filter('[data-live-sort-param="best-match"]'));
        self::assertSame('a-z', $this->puzzleSearchOf($component)->sortBy);
    }

    public function testBrowsingIsMostSolvedFirstWithoutBestMatch(): void
    {
        $client = self::createClient();
        $component = $this->search($client, null, ['sortBy' => 'best-match']);
        $crawler = new Crawler($component->render()->toString());

        self::assertSame('most-solved', $this->activeSort($crawler));
        self::assertCount(0, $crawler->filter('[data-live-sort-param="best-match"]'));
        self::assertNull($this->puzzleSearchOf($component)->sortBy);
    }

    public function testActiveFiltersAreRemovableChipsCountedOnTheFiltersButton(): void
    {
        $client = self::createClient();
        $component = $this->search($client, PlayerFixture::PLAYER_WITH_STRIPE, [
            'brandId' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'pieces' => '500',
            'difficultyTiers' => ['2', '3'],
            'search' => 'Puzzle',
        ]);

        $crawler = new Crawler($component->refresh()->render()->toString());

        // The brand's pill names the brand without the picker's puzzle count, one pill per difficulty tier, the chosen ones first
        self::assertSame(['Remove filter 500 pieces', 'Remove filter Ravensburger', 'Remove filter Easy', 'Remove filter Average'], $this->removable($crawler));
        self::assertSame(
            ['Filters 4 4 active', '500 pieces', 'Ravensburger', 'Easy', 'Average', 'Artist', 'Event', 'My list'],
            $crawler->filter('.filter-bar [data-filter-opens]')->each(static fn (Crawler $pill): string => $pill->text()),
        );
        self::assertSame('false', $crawler->filter('[data-testid="filters-button"]')->attr('aria-expanded'));
        self::assertSame('puzzle-search-filters', $crawler->filter('[data-testid="filters-button"]')->attr('aria-controls'));
        // On a phone beside the count, on a computer at the end of the pills
        self::assertCount(1, $crawler->filter('.filter-row-end .filter-clear.d-lg-none'));
        self::assertCount(1, $crawler->filter('.filter-bar .filter-clear.d-none.d-lg-inline-flex'));
        // The lines of the sheet say what is chosen
        self::assertSame('Brand Ravensburger', $crawler->filter('[data-filter-part="brand"] .filter-line')->text());
        self::assertSame('Artist Any', $crawler->filter('[data-filter-part="artist"] .filter-line')->text());

        // "Show N puzzles" counts what the list shows - the component's own total, no query of its own
        self::assertSame(1, preg_match('/^(\d+) puzzle/', $crawler->filter('#puzzle-search-count')->text(), $found));
        self::assertGreaterThan(0, (int) $found[1]);
        self::assertStringContainsString(sprintf('Show %d puzzle', (int) $found[1]), $crawler->filter('[data-testid="filters-show"]')->text());

        // One tier's × (the props as the member's request left them - a reload here would have no viewer)
        $component->call('removeFilter', ['filter' => PuzzleSearch::FILTER_DIFFICULTY, 'value' => '2']);
        self::assertSame(['3'], $this->propsOf($component)->difficultyTiers);

        // The pieces' ×: the from-to inputs empty too
        $component->call('removeFilter', ['filter' => PuzzleSearch::FILTER_PIECES]);
        $puzzleSearch = $this->propsOf($component);
        self::assertNull($puzzleSearch->pieces);
        self::assertNull($puzzleSearch->piecesMin);
        self::assertNull($puzzleSearch->piecesMax);
        self::assertSame(ManufacturerFixture::MANUFACTURER_RAVENSBURGER, $puzzleSearch->brandId);

        // "Clear all" keeps the typed term and the picked sort
        $component->call('changeSortBy', ['sort' => 'a-z']);
        $component->call('clearFilters');
        $puzzleSearch = $this->propsOf($component);
        self::assertNull($puzzleSearch->brandId);
        self::assertSame([], $puzzleSearch->difficultyTiers);
        self::assertSame('Puzzle', $puzzleSearch->search);
        self::assertSame('a-z', $puzzleSearch->sortBy);

        $crawler = new Crawler($component->render()->toString());
        self::assertSame([], $this->removable($crawler));
        self::assertSame('Filters', $crawler->filter('[data-testid="filters-button"]')->text());
        self::assertCount(1, $crawler->filter('.filter-clear'), 'only the one of the sheet');
        self::assertNotNull($crawler->filter('.filter-sheet-foot [data-live-action-param="clearFilters"]')->attr('disabled'));
    }

    public function testAGuestGetsNoPillForAMembersOnlyFilter(): void
    {
        $client = self::createClient();
        $component = $this->search($client, null, ['difficultyTiers' => ['2'], 'list' => 'wishlist', 'pieces' => '1000-1500']);

        $crawler = new Crawler($component->refresh()->render()->toString());

        self::assertSame(['Remove filter 1000–1500 pieces'], $this->removable($crawler));
        self::assertSame(
            ['', 'pieces', 'brand', 'artist', 'event'],
            $crawler->filter('.filter-bar [data-filter-opens]')->each(static fn (Crawler $pill): string => (string) $pill->attr('data-filter-opens')),
        );

        // The difficulty is a locked line in the sheet: no field, no level, nothing it would open
        $locked = $crawler->filter('[data-testid="filter-locked-difficulty"]');
        self::assertSame('Difficulty Members', $locked->text());
        self::assertSame('#membersExclusiveModal', $locked->attr('data-bs-target'));
        self::assertNull($locked->attr('data-bs-toggle'), 'the script closes the sheet before the window opens');
        self::assertCount(0, $crawler->filter('[data-filter-part="difficulty"], [data-model="difficultyTiers"], .filter-place .diff-icon'));
    }

    /**
     * What an address of the time before the pills could carry (bookmarks, shared links, "Back")
     *
     * @param array<string, mixed> $props
     */
    #[DataProvider('oldAddresses')]
    public function testAnOldAddressStillFilters(array $props, string $pill): void
    {
        $client = self::createClient();
        $crawler = new Crawler($this->search($client, PlayerFixture::PLAYER_WITH_STRIPE, $props)->refresh()->render()->toString());

        self::assertSame([$pill], $this->removable($crawler));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function oldAddresses(): iterable
    {
        yield 'brand' => [['brandId' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER], 'Remove filter Ravensburger'];
        yield 'one piece count' => [['pieces' => '500'], 'Remove filter 500 pieces'];
        yield 'a preset' => [['pieces' => '495-505'], 'Remove filter 500 pieces'];
        yield 'a range without an end' => [['pieces' => '2000-'], 'Remove filter 2000+ pieces'];
        yield 'a list' => [['list' => 'wishlist'], 'Remove filter Wishlist'];
        yield 'a difficulty' => [['difficultyTiers' => ['0']], 'Remove filter Difficulty: Unknown'];
    }

    public function testTheScannerIsAMembersToolAndEveryFieldIsThereOnce(): void
    {
        $client = self::createClient();
        $crawler = new Crawler($this->search($client, PlayerFixture::PLAYER_WITH_STRIPE)->render()->toString());

        // A member's button starts the shared scanner, which fills this page's search field
        self::assertCount(1, $crawler->filter('.search-field[data-controller~="barcode-scanner"] input[data-model="debounce(300)|search"][data-barcode-scanner-target="input"]'));
        self::assertCount(1, $crawler->filter('.search-field-scan[data-barcode-scanner-target="toggleButton"]'));
        self::assertCount(1, $crawler->filter('.search-field [data-barcode-scanner-target="wrapper"]'));

        // The web: one sheet that is the panel under a pill from `lg`, every filter field once
        self::assertCount(1, $crawler->filter('#puzzle-search-filters.offcanvas-lg.offcanvas-bottom'));
        self::assertCount(1, $crawler->filter('[data-model="on(change)|brandId"]'));
        self::assertCount(1, $crawler->filter('#sortingDropdown'));

        self::ensureKernelShutdown();
        $client = self::createClient();
        $crawler = new Crawler($this->search($client, PlayerFixture::PLAYER_REGULAR)->render()->toString());

        // Anybody else: the lock and the members' modal, no camera
        self::assertCount(1, $crawler->filter('.search-field-scan[data-bs-toggle="modal"][data-bs-target="#membersExclusiveModal"] .search-field-scan-lock'));
        self::assertCount(0, $crawler->filter('[data-barcode-scanner-target="toggleButton"]'));
        self::assertCount(0, $crawler->filter('[data-barcode-scanner-target="wrapper"]'));
    }

    public function testNothingFoundOffersTheNextStep(): void
    {
        $client = self::createClient();
        $member = $this->nothingFound($client, PlayerFixture::PLAYER_WITH_STRIPE, ['search' => 'Zyxwvut']);

        self::assertSame('Nothing found for “Zyxwvut”', $member->filter('.nothing-here-title')->text());
        self::assertSame('Scan the barcode', $member->filter('button.btn-primary[data-action="press#press"]')->text());
        self::assertSame('.puzzle-search [data-barcode-scanner-target="toggleButton"]', $member->filter('button.btn-primary')->attr('data-press-for-value'));
        self::assertSame(['/en/puzzle-add'], $member->filter('a.nothing-here-quiet')->extract(['href']));

        // A code is on the box already: it comes along to the form
        $code = $this->nothingFound($client, null, ['search' => '4099999999999']);
        self::assertSame(['/en/puzzle-add?ean=4099999999999'], $code->filter('a')->extract(['href']));
        self::assertCount(0, $code->filter('button'));

        // As printed on the box, with gaps - but never two numbers of pieces, or a brand's code with a letter
        foreach (['4 099999 999999' => '?ean=4099999999999', '978-99-99999-99-9' => '?ean=9789999999999', '7001-7002' => '', '99999-9999-X' => ''] as $typed => $query) {
            self::assertSame(['/en/puzzle-add' . $query], $this->nothingFound($client, null, ['search' => $typed])->filter('a')->extract(['href']), $typed);
        }

        $filtered = $this->nothingFound($client, null, ['pieces' => '7001-7002', 'search' => 'Zyxwvut']);
        self::assertSame('Nothing found for “Zyxwvut” with this filter', $filtered->filter('.nothing-here-title')->text());
        self::assertSame('Clear all', $filtered->filter('button[data-live-action-param="clearFilters"]')->text());

        // The bar's own "Clear all" goes while the empty place has one; the sheet keeps its own
        $page = new Crawler($this->search($client, null, ['pieces' => '7001-7002'])->refresh()->render()->toString());
        self::assertCount(1, $page->filter('.filter-pill-remove'));
        self::assertCount(1, $page->filter('.filter-clear'), 'only the one of the sheet');
        self::assertCount(1, $page->filter('.nothing-here [data-live-action-param="clearFilters"]'));

        self::assertSame('No puzzle fits this filter', $this->nothingFound($client, null, ['pieces' => '7001-7002'])->filter('.nothing-here-title')->text());

        // Not a member: no scanner to press
        self::ensureKernelShutdown();
        $other = $this->nothingFound(self::createClient(), PlayerFixture::PLAYER_REGULAR, ['search' => 'Zyxwvut']);
        self::assertSame(['/en/puzzle-add'], $other->filter('a.btn-primary')->extract(['href']));
        self::assertCount(0, $other->filter('button'));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function nothingFound(KernelBrowser $client, null|string $playerId, array $data): Crawler
    {
        return new Crawler($this->search($client, $playerId, $data)->refresh()->render()->toString())->filter('.nothing-here');
    }

    public function testTheAppsGetTheSheetAtEveryWidth(): void
    {
        $client = self::createClient();
        $client->setServerParameter('HTTP_USER_AGENT', self::NATIVE_IOS_USER_AGENT);
        $crawler = new Crawler($this->search($client, null)->render()->toString());

        self::assertCount(1, $crawler->filter('#puzzle-search-filters.offcanvas.offcanvas-bottom[data-native-prevent-pull-to-refresh]'));
        self::assertCount(0, $crawler->filter('.offcanvas-lg'));
        self::assertCount(0, $crawler->filter('details'), 'The old inline expander is gone');
    }

    /**
     * @return list<string>
     */
    private function removable(Crawler $crawler): array
    {
        return $crawler->filter('.filter-pill-remove')->each(static fn (Crawler $button): string => (string) $button->attr('aria-label'));
    }

    private function activeSort(Crawler $crawler): null|string
    {
        return $crawler->filter('[data-live-action-param="changeSortBy"][aria-current="true"]')->attr('data-live-sort-param');
    }

    /**
     * The instance rebuilt from the props of the last response, with its puzzles loaded as a render would
     */
    private function puzzleSearchOf(TestLiveComponent $component): PuzzleSearch
    {
        $puzzleSearch = $component->component();
        self::assertInstanceOf(PuzzleSearch::class, $puzzleSearch);
        $puzzleSearch->loadData();

        return $puzzleSearch;
    }

    /**
     * The props of the last response as they are (normalised by that request's viewer), without loading anything
     */
    private function propsOf(TestLiveComponent $component): PuzzleSearch
    {
        $puzzleSearch = $component->component();
        self::assertInstanceOf(PuzzleSearch::class, $puzzleSearch);

        return $puzzleSearch;
    }

    private function listOf(TestLiveComponent $component): null|string
    {
        $puzzleSearch = $component->component();
        self::assertInstanceOf(PuzzleSearch::class, $puzzleSearch);

        return $puzzleSearch->list;
    }

    /**
     * @return list<string>
     */
    private function optionValues(Crawler $crawler): array
    {
        return array_values(array_filter(
            $crawler->filter('#puzzle-search-list option')->each(static fn (Crawler $option): string => (string) $option->attr('value')),
            static fn (string $value): bool => $value !== '',
        ));
    }
}
