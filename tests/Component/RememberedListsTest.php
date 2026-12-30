<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use ReflectionClass;
use ReflectionProperty;
use SpeedPuzzling\Web\Component\MarketplaceListing;
use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Component\PuzzleSearch;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Tests\PopularPuzzlesSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;

/**
 * "Remember my filters" on the marketplace and in the puzzle database (docs/design-system/filters.md): nobody's own lists, so only for
 * whoever is signed in. One's results: RememberedResultsTest; the browser's part: RememberedListsScriptTest.
 *
 * @phpstan-type State array{chosen: string, private: null, opened: bool, typed: bool}
 * @phpstan-type Entry array{chosen: string, private: null, seen: array{newest: string, rows: int}, player: string}
 */
final class RememberedListsTest extends WebTestCase
{
    use LiveComponentBrowserRequests;
    use PopularPuzzlesSeeding;

    private const string VIEWER = PlayerFixture::PLAYER_WITH_STRIPE;

    /** list => address, component, a filter and an order as the models of the page, the same as the address says them, a row, the count */
    private const array LISTS = [
        'marketplace' => [
            '/en/marketplace', 'MarketplaceListing',
            ['condition' => 'like_new', 'sort' => 'price_asc'], 'condition=like_new&sort=price_asc',
            '[id^="marketplace-listing-"]', '#marketplace-count',
        ],
        'puzzles' => [
            '/en/puzzle', 'PuzzleSearch',
            ['brandId' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'sortBy' => 'a-z'], 'brand=' . ManufacturerFixture::MANUFACTURER_RAVENSBURGER . '&sortBy=a-z',
            '#puzzle-search-results [id^="puzzle-list-item-"]', '#puzzle-search-count',
        ],
    ];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAVisitOpensWithWhatWasKept(): void
    {
        TestingLogin::asPlayer($this->client, self::VIEWER);

        foreach (self::LISTS as $name => [$url, , $models, $chosen, $row, $count]) {
            $whole = $this->visit($name);
            $topics = $this->client->getCrawler()->filter('[data-mercure-hub-topics-value]')->attr('data-mercure-hub-topics-value');
            self::assertContains('/unread-count/' . self::VIEWER, (array) json_decode((string) $topics, true), 'From here remembered_lists.js knows who is signed in');
            $all = $this->rows($name, $whole);
            self::assertSame(['chosen' => '', 'private' => null, 'opened' => false, 'typed' => false], $this->state($whole), $name);
            self::assertSame(['player' => self::VIEWER, 'list' => $name, 'seen' => ['newest' => '', 'rows' => 0]], json_decode((string) $whole->filter('[data-remembers]')->attr('data-remembers'), true), 'Nothing one adds, so it never opens whole for that');
            self::assertNull($whole->filter('[data-remembers]')->attr('checked'), 'Off until they switch it on');
            self::assertCount(1, $whole->filter('.opens-later-shapes'));
            self::assertCount(0, $whole->filter('.opens-later-shapes')->filter($row), 'Grey shapes are no rows');

            $this->client->setServerParameter('HTTP_X_LIVE_URL', $url);
            $left = $this->list($name, $this->browserLiveRequest($this->client, $whole, updated: $models));
            $rows = $this->rows($name, $left);
            self::assertGreaterThan(0, count($rows), $name);
            self::assertNotSame($all, $rows, $name);
            self::assertSame(['chosen' => $chosen, 'private' => null, 'opened' => false, 'typed' => false], $this->state($left));
            self::assertCount(0, $left->filter('[data-testid="remembered-note"]'));

            // A visit inside the site: the page's first answer has them
            $opened = $this->visit($name, $this->entry($chosen));
            self::assertSame($rows, $this->rows($name, $opened), $name);
            self::assertSame(['chosen' => $chosen, 'private' => null, 'opened' => true, 'typed' => false], $this->state($opened));
            self::assertCount(1, $opened->filter('[data-testid="remembered-note"]'));
            self::assertSame($left->filter($count)->text(), $opened->filter($count)->text(), 'Not "12 of 214": that is for a list of one\'s own');

            // A page the browser loaded itself asks once more
            $asked = $this->list($name, $this->browserLiveRequest($this->client, $whole, updated: ['toOpen' => json_encode($this->entry($chosen), JSON_THROW_ON_ERROR)]));
            $address = (string) $this->client->getResponse()->headers->get('X-Live-Url');
            self::assertSame($rows, $this->rows($name, $asked), $name);
            self::assertTrue($this->state($asked)['opened']);
            self::assertStringContainsString(explode('&', $chosen)[0], $address);
            self::assertStringNotContainsString('toOpen', $address);
            self::assertSame('', self::renderedLiveProps($asked)['toOpen'] ?? null, 'Read once');

            // Pulled to refresh in the apps, or their own refresh: the same list, and nothing is said of last time
            $again = ['again' => true] + $this->entry($chosen);
            $pulled = $this->list($name, $this->browserLiveRequest($this->client, $whole, updated: ['toOpen' => json_encode($again, JSON_THROW_ON_ERROR)]));

            foreach ([$pulled, $this->visit($name, $again)] as $shownAgain) {
                self::assertSame($rows, $this->rows($name, $shownAgain), $name);
                self::assertSame(['chosen' => $chosen, 'private' => null, 'opened' => false, 'typed' => false], $this->state($shownAgain));
                self::assertCount(0, $shownAgain->filter('[data-testid="remembered-note"]'));
            }

            // Back: as it was left, with the line, or the rows would stand higher by it
            $back = $this->back($name, $opened, $chosen);
            self::assertSame($rows, $this->rows($name, $back), $name);
            self::assertCount(1, $back->filter('[data-testid="remembered-note"]'), $name);
            self::assertCount(0, $this->back($name, $opened, 'pieces=1000&piecesMin=1000&piecesMax=1000')->filter('[data-testid="remembered-note"]'), 'Another list than the one that was left');
            self::assertCount(0, $left->filter('[data-kept-rows]'), 'Nothing to say of a list they filtered themselves');

            // Changed, and changed back: the person's own now
            [$order, $picked] = [array_key_last($models), $models[array_key_last($models)]];
            $changed = $this->list($name, $this->browserLiveRequest($this->client, $opened, updated: [$order => $name === 'puzzles' ? 'z-a' : 'price_desc']));
            self::assertFalse($this->state($changed)['opened']);
            self::assertFalse($this->state($this->list($name, $this->browserLiveRequest($this->client, $changed, updated: [$order => $picked])))['opened']);
        }
    }

    public function testOnlyThePersonTheyWereKeptForGetsThem(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);

        foreach (self::LISTS as $name => [, , , $chosen]) {
            $whole = $this->visit($name);
            // The page was made for somebody else, who signed out in another tab
            self::assertSame($this->rows($name, $whole), $this->rows($name, $this->visit($name, $this->entry($chosen))), $name);
            $asked = $this->browserLiveRequest($this->client, $whole, updated: ['toOpen' => json_encode($this->entry($chosen), JSON_THROW_ON_ERROR)]);
            self::assertSame($this->rows($name, $whole), $this->rows($name, $asked), $name);

            foreach ([null, 7, [], ['chosen' => 7], ['player' => 7] + $this->entry($chosen), $this->entry('condition[]=x&brand[]=x&sort[]=x&piecesMin=x&priceMin=x&period[]=x', PlayerFixture::PLAYER_REGULAR)] as $nonsense) {
                self::assertSame($this->rows($name, $whole), $this->rows($name, $this->visit($name, $nonsense)), $name);
            }
        }

        $this->client->request('GET', '/logout');
        $this->client->getCookieJar()->clear();

        foreach (self::LISTS as $name => [$url, , , $chosen]) {
            $guest = $this->visit($name);
            self::assertCount(0, $this->client->getCrawler()->filter('[data-remembers], [data-state], .opens-later-shapes, [data-controller~="remembered-list"], [data-mercure-hub-topics-value]'), $name);
            self::assertSame($this->rows($name, $guest), $this->rows($name, $this->visit($name, $this->entry($chosen))), $url);
        }
    }

    /**
     * The event is for one trip and what was typed for one search; the offers of one puzzle are no list to come back to
     */
    public function testWhatIsForOneVisitIsNotKept(): void
    {
        TestingLogin::asPlayer($this->client, self::VIEWER);
        $whole = $this->visit('marketplace');
        $atEvent = $this->list('marketplace', $this->browserLiveRequest($this->client, $whole, updated: [
            'event' => MarketplaceEventFixture::COMPETITION_SWAP_FAIR, 'onlyBringing' => true, 'search' => 'Puzzle', 'sort' => 'relevance', 'shipToMyCountry' => true, 'piecesMin' => 500, 'piecesMax' => 500, 'priceMax' => 80.5,
        ]));
        self::assertCount(1, $atEvent->filter('[data-testid="marketplace-event-context"]'));
        self::assertSame(['piecesMin' => '500', 'piecesMax' => '500', 'priceMax' => '80.5', 'shipToMyCountry' => '1'], $this->said($atEvent));
        self::assertTrue($this->state($atEvent)['typed']);
        // A link to an event: its own rows are right at once
        self::assertCount(0, $this->list('marketplace', $this->client->request('GET', '/en/marketplace?event=' . MarketplaceEventFixture::COMPETITION_SWAP_FAIR))->filter('.opens-later-shapes'));

        $offersOfOne = $this->list('marketplace', $this->client->request('GET', '/en/marketplace/puzzle/' . PuzzleFixture::PUZZLE_500_01));
        self::assertCount(0, $offersOfOne->filter('[data-remembers], [data-state], .opens-later-shapes'));

        $whole = $this->visit('puzzles');
        $searched = $this->list('puzzles', $this->browserLiveRequest($this->client, $whole, updated: ['search' => 'Puzzle', 'sortBy' => 'most-solved', 'pieces' => '500']));
        self::assertSame(['pieces' => '500'], $this->said($searched));
        self::assertTrue($this->state($searched)['typed'], 'A search takes the window of the starting view away, which is no choice of theirs');
    }

    public function testTheWindowOfTheStartingViewIsKeptLikeAnOrder(): void
    {
        self::quietFixtures();
        self::clearPopularCache();
        self::seedPopularWeek();
        TestingLogin::asPlayer($this->client, self::VIEWER);
        $whole = $this->visit('puzzles');

        foreach (['month', 'all-time'] as $period) {
            $tapped = $this->list('puzzles', $this->browserLiveRequest($this->client, $whole, 'changePeriod', args: ['period' => $period]));
            self::assertSame('period=' . $period, $this->state($tapped)['chosen']);

            $opened = $this->visit('puzzles', $this->entry('period=' . $period));
            self::assertNotEmpty($this->rows('puzzles', $opened), $period);
            self::assertSame($this->rows('puzzles', $tapped), $this->rows('puzzles', $opened), $period);
            self::assertCount(1, $opened->filter('.popular-head'));
            self::assertCount(0, $opened->filter('[data-testid="remembered-note"]'), 'No filter is on');
        }

        self::clearPopularCache();
    }

    public function testWhatIsGoneDropsOutAndAnEmptyListSaysWhy(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);
        $gone = '018d0000-0000-0000-0000-00000000dead';
        $kept = fn (string $chosen): array => $this->entry($chosen, PlayerFixture::PLAYER_REGULAR);

        // Without a membership no difficulty; an artist nobody offers; a collection of somebody else's
        $offers = $this->visit('marketplace', $kept('sort=price_asc&manufacturer=' . $gone . '&artist=' . $gone . '&difficulty%5B0%5D=2'));
        self::assertSame(['sort' => 'price_asc'], $this->said($offers));
        self::assertCount(0, $offers->filter('[data-testid="remembered-note"]'));
        $puzzles = $this->visit('puzzles', $kept('sortBy=a-z&artist=' . $gone . '&difficultyTiers%5B0%5D=2&list=collection:' . $gone));
        self::assertSame(['sortBy' => 'a-z'], $this->said($puzzles));

        foreach (['marketplace' => 'priceMin=99999&condition=new', 'puzzles' => 'pieces=99998&list=wishlist'] as $name => $chosen) {
            $empty = $this->visit($name, $kept($chosen));
            self::assertSame([], $this->rows($name, $empty), $name);
            self::assertStringContainsString('They are on from last time.', $empty->filter('[data-testid="nothing-found"]')->text(), $name);
            self::assertCount(0, $empty->filter('[data-testid="remembered-note"]'));
        }

        // Nobody offers what is on their wish list: it is empty
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_FAVORITES);
        $wished = $this->visit('marketplace', $this->entry('onMyWishlist=1', PlayerFixture::PLAYER_WITH_FAVORITES))->filter('[data-testid="nothing-found"]');
        self::assertCount(1, $wished);
        self::assertStringContainsString('It is on from last time.', $wished->text());
    }

    /**
     * The browser knows by their names that an address has a filter, and then leaves it alone
     */
    public function testTheScriptKnowsEveryFilterOfTheAddresses(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../../assets/remembered_lists.js');

        foreach (['results' => PlayerSolvedPuzzles::class, 'marketplace' => MarketplaceListing::class, 'puzzles' => PuzzleSearch::class] as $list => $component) {
            self::assertSame(1, preg_match('/^    ' . $list . ': \{\s+names: \[([^\]]+)\]/m', $script, $found), $list);
            $names = [];

            foreach (new ReflectionClass($component)->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                $prop = ($property->getAttributes(LiveProp::class)[0] ?? null)?->newInstance();
                $mapping = $prop?->url();

                if ($mapping instanceof UrlMapping) {
                    $names[] = $mapping->as ?? $property->getName();
                }
            }

            self::assertEqualsCanonicalizing($names, preg_split('/[\s,\']+/', $found[1], flags: PREG_SPLIT_NO_EMPTY), $list);
        }
    }

    /**
     * As remembered_lists.js sends it
     */
    private function visit(string $name, mixed $entry = null): Crawler
    {
        return $this->list($name, $this->client->request('GET', self::LISTS[$name][0], server: $entry === null ? [] : self::header([['of' => $name, 'opens' => $entry]])));
    }

    /**
     * As kept_rows.js asks. The puzzle database with a filter in its address comes in two steps: the page, then its rows
     */
    private function back(string $name, Crawler $left, string $query): Crawler
    {
        $kept = (string) $left->attr('data-kept-rows');
        self::assertNotSame('', $kept, $name);
        $page = $this->list($name, $this->client->request('GET', self::LISTS[$name][0] . '?' . $query, server: self::header([json_decode($kept, true, flags: JSON_THROW_ON_ERROR)])));

        return $name === 'puzzles' ? $this->list($name, $this->browserLiveRequest($this->client, $page)) : $page;
    }

    /**
     * @param list<mixed> $lists
     *
     * @return array<string, string>
     */
    private static function header(array $lists): array
    {
        return ['HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode(json_encode($lists, JSON_THROW_ON_ERROR))];
    }

    private function list(string $name, Crawler $page): Crawler
    {
        self::assertResponseIsSuccessful();
        $list = $page->filter('[data-live-name-value="' . self::LISTS[$name][1] . '"]');
        self::assertCount(1, $list);

        return $list;
    }

    /**
     * @return Entry
     */
    private function entry(string $chosen, string $player = self::VIEWER): array
    {
        return ['chosen' => $chosen, 'private' => null, 'seen' => ['newest' => '', 'rows' => 0], 'player' => $player];
    }

    /**
     * @return State
     */
    private function state(Crawler $list): array
    {
        /** @var State $state */
        $state = json_decode((string) $list->filter('[data-remembered-list-target="state"]')->attr('data-state'), true, flags: JSON_THROW_ON_ERROR);

        return $state;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function said(Crawler $list): array
    {
        parse_str($this->state($list)['chosen'], $said);

        return $said;
    }

    /**
     * @return list<string>
     */
    private function rows(string $name, Crawler $list): array
    {
        return $list->filter(self::LISTS[$name][4])->each(static fn (Crawler $row): string => (string) $row->attr('id'));
    }
}
