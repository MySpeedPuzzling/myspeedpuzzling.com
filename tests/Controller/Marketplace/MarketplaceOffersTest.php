<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Marketplace;

use Doctrine\DBAL\Connection;
use ReflectionClass;
use ReflectionProperty;
use SpeedPuzzling\Web\Component\MarketplaceListing;
use SpeedPuzzling\Web\Query\GetMarketplaceListings;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LinksPuzzleArtists;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;

/**
 * "Show more" on the marketplace brings only the next offers (MarketplaceOffersController): page after page they are the very list
 * the page shows when Back asks for as many at once - same offers, same cards, same divider, for the same viewer.
 */
final class MarketplaceOffersTest extends WebTestCase
{
    use LinksPuzzleArtists;

    private const string FAIR = MarketplaceEventFixture::COMPETITION_SWAP_FAIR;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->offers();
    }

    public function testPageAfterPageIsTheListAskedForAtOnce(): void
    {
        $this->assertPagesAreTheWholeList(['', '?sort=price_asc', '?sort=name_desc&listingType=sell', '?search=Measured&sort=relevance', '?event=' . self::FAIR]);

        // A member's cards say a level and a time, and they may sort by it
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->assertPagesAreTheWholeList(['?sort=hardest', '?difficulty[]=0']);
    }

    /**
     * What they bring may end anywhere, also exactly where a page does
     */
    public function testTheEventsDividerStandsOnceWhereverAPageEnds(): void
    {
        $fixtures = 2;

        foreach ([5, 21, 30, 42] as $brought) {
            $this->bring($brought - $fixtures);
            [$cards] = $this->pageAfterPage('?event=' . self::FAIR);
            $dividers = array_keys(array_filter($cards, static fn (string $card): bool => str_contains($card, 'mpe-divider')));

            // Two answers may both say it: the one with the first offer to ask for, and every one after it. The script keeps the first
            self::assertSame($brought, $dividers[0], "{$brought} brought");
            self::assertCount(1, array_unique(array_map(static fn (int $at): string => $cards[$at], $dividers)));
            self::assertCount($brought, array_filter($cards, static fn (string $card): bool => str_contains($card, 'data-testid="listing-bringing"')));
        }
    }

    public function testShowAllBringsTheRestOfAListThatFits(): void
    {
        $page = $this->browser->request('GET', '/en/marketplace');
        $total = $this->total($page);
        $all = $this->answer((string) $page->filter('[data-puzzle-load-more-target="all"]')->attr('data-next-url'));

        self::assertCount($total - 21, $this->cardsIn($all['html']));
        self::assertSame([false, null, null], [$all['hasMore'], $all['nextUrl'], $all['allUrl']]);

        $this->offers(from: 1000, to: 1450);
        $longer = $this->browser->request('GET', '/en/marketplace');
        self::assertCount(0, $longer->filter('[data-puzzle-load-more-target="all"]'));
        self::assertCount(21, $this->cardsIn($this->answer('/en/marketplace-offers?offset=21&all=1')['html']), 'Typed by hand for a list that is too long');
    }

    /**
     * An address can be typed: what only members or somebody signed in may use stays without effect, and nonsense brings no error
     */
    public function testTheAddressGivesNobodyMoreThanThePage(): void
    {
        $plain = $this->answer('/en/marketplace-offers?offset=21')['html'];

        foreach (['sort=hardest', 'difficulty[]=0', 'myOffers=1', 'onMyWishlist=1', 'event=nonsense', 'puzzleId=nonsense', 'sort[]=x&search[]=y'] as $query) {
            self::assertSame($this->idsIn($plain), $this->idsIn($this->answer('/en/marketplace-offers?offset=21&' . $query)['html']) ?: [$query], $query);
        }

        foreach (['-5', '99999999999999999999999', '1.5', ''] as $offset) {
            $this->answer('/en/marketplace-offers?offset=' . $offset);
        }

        self::assertSame([], $this->cardsIn($this->answer('/en/marketplace-offers?offset=5000')['html']));
        self::assertFalse($this->answer('/en/marketplace-offers?offset=5000')['hasMore']);
    }

    /**
     * A filter the component gets one day must be in the next page's address and be read from it, or that page is of another list
     */
    public function testTheNextOffersKnowEveryFilterOfThePage(): void
    {
        self::linkArtists(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_CLARA]);
        $listings = self::getContainer()->get(GetMarketplaceListings::class);
        $chosen = [
            'search' => 'Measured', 'manufacturer' => $listings->getManufacturersWithActiveListings()[0]['manufacturer_id'], 'artist' => ArtistFixture::ARTIST_CLARA,
            'piecesMin' => '400', 'piecesMax' => '900', 'listingType' => 'sell', 'priceMin' => '1.5', 'priceMax' => '90', 'condition' => 'like_new',
            'shipToMyCountry' => '1', 'sellerCountry' => 'cz', 'sort' => 'hardest', 'myOffers' => '1', 'onMyWishlist' => '1', 'difficulty' => ['2'],
            'event' => self::FAIR, 'onlyBringing' => '1',
        ];

        foreach (['a member' => [PlayerFixture::PLAYER_WITH_STRIPE, 'myOffers'], 'a player' => [PlayerFixture::PLAYER_REGULAR, 'difficulty', 'sort']] as $who => $without) {
            TestingViewer::signIn(self::getContainer(), array_shift($without));
            $listing = self::getContainer()->get(MarketplaceListing::class);
            $listing->openNextOffers($chosen + ['puzzleId' => PuzzleFixture::PUZZLE_500_01]);
            parse_str((string) parse_url($listing->getNextOffersUrl(), PHP_URL_QUERY), $said);
            self::assertTrue(self::getContainer()->get(MarketplaceListing::class)->openNextOffers($said), "{$who}: the address means the same list");
            unset($said['list']);
            self::assertEquals(array_diff_key($chosen, array_flip($without)) + ['puzzleId' => PuzzleFixture::PUZZLE_500_01, 'offset' => '0'], $said, $who);
        }

        $filters = array_filter(
            new ReflectionClass(MarketplaceListing::class)->getProperties(),
            static fn (ReflectionProperty $property): bool => ($property->getAttributes(LiveProp::class)[0] ?? null)?->newInstance()->url() instanceof UrlMapping,
        );
        self::assertEqualsCanonicalizing(array_values(array_map(static fn (ReflectionProperty $filter): string => $filter->getName(), $filters)), array_keys($chosen), 'A new filter: add it here');
    }

    /**
     * The offers of one puzzle go on as the offers of that puzzle, and a signed-in answer is nobody else's
     */
    public function testOnePuzzlesOffersStayThatPuzzles(): void
    {
        $now = TestClock::SQL_NOW;
        $this->database()->executeStatement(
            "WITH sellers AS (
                INSERT INTO player (id, code, name, registered_at) SELECT gen_uuid_v7(), 'measured' || n, 'Measured Seller ' || n, {$now} FROM generate_series(1, 60) AS n RETURNING id
             )
             INSERT INTO sell_swap_list_item (id, player_id, puzzle_id, listing_type, price, condition, added_at, published_on_marketplace, reserved)
             SELECT gen_uuid_v7(), id, :puzzle, 'sell', 10, 'like_new', {$now}, true, false FROM sellers",
            ['puzzle' => PuzzleFixture::PUZZLE_500_01],
        );
        $page = $this->browser->request('GET', '/en/marketplace/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        $next = $this->answer($this->nextUrl($page));

        self::assertCount(21, $this->cardsIn($next['html']));
        self::assertStringContainsString('puzzleId=' . PuzzleFixture::PUZZLE_500_01, (string) $next['nextUrl']);
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * Signed out in another tab: the list of wishes is one of all offers now, so these are not the next ones of the page. It gets
     * the size to draw its own list with
     */
    public function testTheNextOffersOfAnotherListAreRefused(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $next = $this->nextUrl($this->browser->request('GET', '/en/marketplace?sort=price_asc'));
        $this->answer($next);

        $this->browser->restart();
        $this->browser->request('GET', $next);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('{"grown":{"page":2}}', $this->browser->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * @param list<string> $lists
     */
    private function assertPagesAreTheWholeList(array $lists): void
    {
        foreach ($lists as $list) {
            [$cards, $kept, $last] = $this->pageAfterPage($list);
            $back = $this->browser->request('GET', '/en/marketplace' . $list, server: ['HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode('[' . $kept . ']')]);
            $whole = $this->cardsOf($back);

            self::assertGreaterThan(60, count($whole), $list);
            self::assertSame(array_values(array_unique($cards)), $whole, $list);
            self::assertSame($kept, $back->filter('[data-kept-rows]')->attr('data-kept-rows'), $list);
            self::assertCount(1, $back->filter('[data-kept-rows]'), $list);
            self::assertSame($last['countLabel'], $back->filter('[data-show-more-count]')->text(), $list);
            self::assertSame($last['buttonLabel'], $back->filter('[data-show-more-label]')->text(), $list);
            self::assertSame($last['nextUrl'], $this->nextUrl($back), $list);
        }
    }

    /**
     * The page and two taps on "Show more"
     *
     * @return array{list<string>, string, array{html: string, hasMore: bool, nextUrl: null|string, allUrl: null|string, buttonLabel: string, countLabel: string, keptRows: string, grown: array{page: int}}}
     */
    private function pageAfterPage(string $list): array
    {
        $page = $this->browser->request('GET', '/en/marketplace' . $list);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-kept-rows]'), 'Nothing was opened yet');
        self::assertCount(1, $page->filter('[data-puzzle-load-more-target="button"]'), $list . ': longer than a page');
        $second = $this->answer($this->nextUrl($page));
        $third = $this->answer((string) $second['nextUrl']);
        self::assertSame([2, 3], [$second['grown']['page'], $third['grown']['page']]);

        return [[...$this->cardsOf($page), ...$this->cardsIn($second['html']), ...$this->cardsIn($third['html'])], $third['keptRows'], $third];
    }

    private function nextUrl(Crawler $page): string
    {
        return (string) $page->filter('[data-puzzle-load-more-target="button"]')->attr('data-next-url');
    }

    private function total(Crawler $page): int
    {
        self::assertSame(1, preg_match('/(\d+)$/', $page->filter('[data-show-more-count]')->text(), $found));

        return (int) $found[1];
    }

    /**
     * @return array{html: string, hasMore: bool, nextUrl: null|string, allUrl: null|string, buttonLabel: string, countLabel: string, keptRows: string, grown: array{page: int}}
     */
    private function answer(string $address): array
    {
        $this->browser->request('GET', $address);
        self::assertResponseIsSuccessful($address);

        /** @var array{html: string, hasMore: bool, nextUrl: null|string, allUrl: null|string, buttonLabel: string, countLabel: string, keptRows: string, grown: array{page: int}} $answer */
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $answer;
    }

    /**
     * @return list<string>
     */
    private function cardsIn(string $html): array
    {
        return $this->cardsOf(new Crawler('<div class="offer-grid">' . $html . '</div>'));
    }

    /**
     * @return list<string>
     */
    private function cardsOf(Crawler $page): array
    {
        return $page->filter('.offer-grid')->children()->each(static fn (Crawler $card): string => $card->outerHtml());
    }

    /**
     * @return list<string>
     */
    private function idsIn(string $html): array
    {
        return new Crawler('<div class="offer-grid">' . $html . '</div>')->filter('.offer-grid')->children()->each(static fn (Crawler $card): string => (string) $card->attr('id'));
    }

    private function bring(int $offers): void
    {
        $this->database()->executeStatement('DELETE FROM sell_swap_list_item_event WHERE sell_swap_list_item_id IN (SELECT id FROM sell_swap_list_item WHERE comment LIKE \'Measured offer %\')');
        $this->database()->executeStatement(
            "INSERT INTO sell_swap_list_item_event (sell_swap_list_item_id, competition_id, added_at)
             SELECT id, :event, " . TestClock::SQL_NOW . " FROM sell_swap_list_item WHERE comment LIKE 'Measured offer %' ORDER BY id LIMIT {$offers}",
            ['event' => self::FAIR],
        );
    }

    private function offers(int $from = 1, int $to = 80): void
    {
        $now = TestClock::SQL_NOW;
        $this->database()->executeStatement(
            "WITH puzzles AS (
                INSERT INTO puzzle (id, pieces_count, name, search_names, approved, is_available, manufacturer_id)
                SELECT gen_uuid_v7(), 500 + g % 7, 'Measured ' || g, 'measured ' || g, true, true, (SELECT id FROM manufacturer ORDER BY id LIMIT 1) FROM generate_series({$from}, {$to}) AS g
                RETURNING id, name
             )
             INSERT INTO sell_swap_list_item (id, player_id, puzzle_id, listing_type, price, condition, comment, added_at, published_on_marketplace, reserved)
             SELECT gen_uuid_v7(), :seller, id, 'sell', 5 + length(name), 'like_new', 'Measured offer of ' || name, {$now} - (length(name) * INTERVAL '1 hour'), true, false FROM puzzles",
            ['seller' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
