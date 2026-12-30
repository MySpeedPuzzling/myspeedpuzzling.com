<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Services\CollectionWindow;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Tests\CollectionListAnswers;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Who gets the page of a big collection with its first rows alone (Services\CollectionWindow), and what that page still says of
 * the whole list. The script that brings the rest: FarRowsScriptTest.
 */
final class CollectionWindowTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_ADMIN;
    private const string PAGE = '/en/puzzle-collection/' . self::OWNER;

    /** An ordinary player, and a collection they made */
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PLAYERS_PAGE = '/en/puzzle-collection/' . self::PLAYER;
    private const string PLAYERS_COLLECTION = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    /**
     * @param non-empty-string $address
     */
    #[TestWith(['admins', self::OWNER, self::PAGE], 'an admin, everything they own')]
    #[TestWith([null, self::PLAYER, self::PLAYERS_COLLECTION], 'a player, a collection they made')]
    public function testABigCollectionOfItsOwnerComesWithItsFirstRows(null|string $audience, string $owner, string $address): void
    {
        // null = as the site is set up: everybody
        if ($audience !== null) {
            $this->overrideFeatureFlagEnvValue('COLLECTION_WINDOW', $audience);
        }

        $this->fill(CollectionWindow::FROM, $owner);
        TestingLogin::asPlayer($this->browser, $owner);
        $page = $this->browser->request('GET', $address);

        self::assertResponseIsSuccessful();
        self::assertCount(50, self::rowsOf($page));
        self::assertSame('300 puzzles', $page->filter('#collection-count')->text());
        self::assertStringContainsString('300', $page->filter('[data-collection-filter-target="visibleCount"]')->text());

        // Its script asks for the rest here, and both addresses answer
        $list = $page->filter('[data-controller~="collection-filter"]');
        self::assertSame(CollectionListAnswers::address($address) . '/data.json', $list->attr('data-collection-filter-data-url-value'));
        self::assertSame(CollectionListAnswers::address($address) . '/rows?display=off', $list->attr('data-collection-filter-rows-url-value'));

        // A filter whose use hangs on the whole list is there
        foreach (['pieces', 'brand', 'artist'] as $filter) {
            self::assertCount(1, $page->filter('.filter-sheet [data-filter-part="' . $filter . '"]:not([hidden])'), $filter);
        }

        // Without the script: a plain link, and nothing is out of sight
        $more = $page->filter('[data-collection-filter-target="end"]:not([hidden]) a[data-show-more-target="button"]');
        self::assertSame($address . '?part=2', $more->attr('href'));
        self::assertCount(0, $page->filter('.rows-in-steps'));
        self::assertSame('This page is out of date. Load it again', $page->filter('[data-collection-filter-target="outOfDate"]')->text());
        self::assertSame($address, $page->filter('[data-collection-filter-target="outOfDate"] a')->attr('href'));
        self::assertCount(2, $page->filter('[data-collection-filter-target="waits"][hidden], [data-collection-filter-target="outOfDate"][hidden]'));
        self::assertSame(['index, follow'], $page->filter('meta[name="robots"]')->extract(['content']));

        // The browser cannot print it: a page of its own can, on the web alone
        $print = $page->filter('form[data-action="submit->collection-filter#listToPrint"][target="_blank"][data-turbo="false"]');
        self::assertMatchesRegularExpression('~^/en/collection/(__system_collection__|' . CollectionFixture::COLLECTION_PUBLIC . ')/print$~', (string) $print->attr('action'));
        self::assertSame(['Print the list', ''], [$print->filter('button')->text(), (string) $print->filter('input[name="puzzles"]')->attr('value')]);
        self::assertStringStartsWith('Only some of the puzzles are printed here.', $page->filter('.d-print-block')->text());
        $inTheApp = $this->browser->request('GET', $address, server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)']);
        self::assertCount(50, self::rowsOf($inTheApp));
        self::assertCount(0, $inTheApp->filter('[data-testid="collection-print-link"], .d-print-block'));

        // A remembered order: these rows are not seen before the script knows the right ones
        self::assertCount(1, $page->filter('#collection-list-container > .opens-later-shapes[data-order] + script'));

        $first = self::rowsOf($page);
        $second = $this->browser->click($more->link());
        self::assertCount(50, self::rowsOf($second));
        self::assertSame([], array_intersect($first, self::rowsOf($second)));
        // Nothing that means the whole list, and no page of its own for a search engine
        self::assertCount(0, $second->filter('.filter-place, [data-collection-selection-target], [data-collection-filter-data-url-value]'));
        self::assertSame(['noindex, follow'], $second->filter('meta[name="robots"]')->extract(['content']));
        self::assertStringEndsWith($address, (string) $second->filter('link[rel="canonical"]')->attr('href'));
        self::assertSame([$address, $address . '?part=3'], $second->filter('.page-numbers-arrow')->extract(['href']));

        // More than there are: the last part
        $last = $this->browser->request('GET', $address . '?part=99');
        self::assertSame([$address . '?part=5'], $last->filter('.page-numbers-arrow')->extract(['href']));
        self::assertCount(50, self::rowsOf($last));
    }

    /** What is said above the list is about all of it, not about the rows in the page */
    public function testTheNoticeOfAWishlistCountsTheWholeList(): void
    {
        $this->overrideFeatureFlagEnvValue('COLLECTION_WINDOW', 'everybody');
        $this->fill(CollectionWindow::FROM, self::PLAYER);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE collection SET type = 'wishlist' WHERE id = :id", ['id' => CollectionFixture::COLLECTION_PUBLIC]);
        $database->executeStatement(
            'UPDATE sell_swap_list_item SET published_on_marketplace = true, reserved = false, puzzle_id = (SELECT puzzle_id FROM collection_item WHERE player_id = :owner AND collection_id = :list ORDER BY id LIMIT 1) WHERE id = (SELECT id FROM sell_swap_list_item WHERE player_id <> :owner ORDER BY id LIMIT 1)',
            ['owner' => self::PLAYER, 'list' => CollectionFixture::COLLECTION_PUBLIC],
        );
        // "Confirm your e-mail" would go before the offers
        $database->executeStatement('UPDATE user_account SET email_verified_at = registered_at WHERE user_id = (SELECT user_id FROM player WHERE id = :id)', ['id' => self::PLAYER]);
        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $page = $this->browser->request('GET', self::PLAYERS_COLLECTION);

        self::assertCount(50, self::rowsOf($page));
        self::assertStringStartsWith('1 of 300 puzzles on this list is on the marketplace right now.', $page->filter('[data-testid="wishlist-offers"]')->text());
    }

    /**
     * @param non-empty-string $address
     */
    #[TestWith(['admins', 300, self::PLAYER, self::PLAYERS_PAGE, self::PLAYER], 'a player who is no admin')]
    #[TestWith(['admins', 300, self::PLAYER, self::PLAYERS_COLLECTION, self::PLAYER], 'a player who is no admin, a collection they made')]
    #[TestWith(['admins', 300, self::PLAYER, self::PLAYERS_PAGE, self::OWNER], 'an admin at somebody else')]
    #[TestWith([null, 299, self::OWNER, self::PAGE, self::OWNER], 'one puzzle too few')]
    #[TestWith(['nobody', 300, self::OWNER, self::PAGE, self::OWNER], 'switched off')]
    #[TestWith(['a word nobody knows', 300, self::OWNER, self::PAGE, self::OWNER], 'a mistake in the setting')]
    #[TestWith(['everybody', 300, self::OWNER, self::PAGE, PlayerFixture::PLAYER_REGULAR], 'somebody else')]
    #[TestWith(['everybody', 300, self::OWNER, self::PAGE, null], 'a guest')]
    public function testEverybodyElseHasEveryRowInThePage(null|string $audience, int $puzzles, string $owner, string $address, null|string $viewer): void
    {
        if ($audience !== null) {
            $this->overrideFeatureFlagEnvValue('COLLECTION_WINDOW', $audience);
        }

        $this->fill($puzzles, $owner);

        if ($viewer !== null) {
            TestingLogin::asPlayer($this->browser, $viewer);
        }

        // An address with a part is the whole page to them, and still no page of its own for a search engine
        $page = $this->browser->request('GET', $address . '?part=2');

        self::assertResponseIsSuccessful();
        self::assertCount($puzzles, self::rowsOf($page));
        self::assertCount(0, $page->filter('[data-collection-filter-data-url-value], [data-collection-filter-target="waits"]'));
        self::assertCount(0, $page->filter('#collection-list-container > .opens-later-shapes[data-order]'));
        self::assertCount(1, $page->filter('.rows-in-steps'));
        self::assertCount(0, $page->filter('[data-testid="collection-print-link"], .d-print-block'), 'The browser prints it whole.');
        self::assertCount(1, $page->filter('[data-collection-filter-target="end"][hidden] button[data-action="collection-filter#showMore"]'));
        self::assertSame(['noindex, follow'], $page->filter('meta[name="robots"]')->extract(['content']));
        self::assertStringEndsWith($address, (string) $page->filter('link[rel="canonical"]')->attr('href'));
    }

    /**
     * Back asks for the rows around the reader's place (assets/kept_rows.js): they stand in the page instead of the first ones, in the
     * order they were seen, for the same statements. Everything else on the page is of the whole list as always
     *
     * @param non-empty-string $address
     */
    #[TestWith([self::OWNER, self::PAGE], 'everything they own')]
    #[TestWith([self::PLAYER, self::PLAYERS_COLLECTION], 'a collection they made')]
    public function testBackBringsTheRowsAroundThePlace(string $owner, string $address): void
    {
        $this->overrideFeatureFlagEnvValue('COLLECTION_WINDOW', 'everybody');
        $this->fill(CollectionWindow::FROM, $owner);
        $this->browser->disableReboot();
        TestingLogin::asPlayer($this->browser, $owner);
        $this->browser->request('GET', $address);
        $this->startCountingQueries($this->browser);
        $first = $this->browser->request('GET', $address);
        $statements = $this->queryCount($this->browser);
        self::assertCount(0, $first->filter('[data-around-place]'));
        self::assertStringNotContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));

        $far = self::rowsOf($this->browser->request('GET', $address . '?part=4'));
        $kept = array_reverse(array_slice($far, 10, 30));
        $this->startCountingQueries($this->browser);
        $page = $this->backTo($address, $kept);

        self::assertSame($kept, self::rowsOf($page));
        self::assertSame($statements, $this->queryCount($this->browser));
        self::assertCount(1, $page->filter('[data-around-place]'));
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame('300 puzzles', $page->filter('#collection-count')->text());
        self::assertSame($address . '?part=2', $page->filter('[data-collection-filter-target="end"] a')->attr('href'));

        // A filter is in the address: the rows are named by the device all the same
        self::assertSame([$far[1]], self::rowsOf($this->backTo($address . '?pieces=500', [$far[1]])));

        // Gone since, or never there: left out, the others come
        self::assertSame([$far[1], $far[3]], self::rowsOf($this->backTo($address, [$far[1], PuzzleFixture::PUZZLE_4000, '01a00000-0000-7000-8000-0000000fffff', strtoupper($far[3])])));

        // Nothing of it is on the list, or too many (RequestedRowsAroundPlaceTest has the other refusals): as always
        $always = self::rowsOf($first);
        foreach (['none of them' => [PuzzleFixture::PUZZLE_4000], 'too many' => [...$far, $always[0]]] as $what => $ids) {
            $page = $this->backTo($address, $ids);
            self::assertSame($always, self::rowsOf($page), $what);
            self::assertCount(0, $page->filter('[data-around-place]'), $what);
        }

        self::assertSame($far, self::rowsOf($this->backTo($address . '?part=4', [$always[0]])));
    }

    public function testBackBringsABoxAsItsCard(): void
    {
        $this->fill(CollectionWindow::FROM);
        $this->browser->disableReboot();
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $far = self::rowsOf($this->browser->request('GET', self::PAGE . '?part=4'));
        $messageBus = self::getContainer()->get(MessageBusInterface::class);
        $boxId = PuzzleBoxSeeding::box($messageBus, [$far[0], $far[1]]);
        $other = PuzzleBoxSeeding::box($messageBus, [$far[2], $far[3]], 'Another');

        $boxes = static fn (Crawler $page): array => $page->filter('#collection-list-container [data-box-id]')->extract(['data-box-id']);
        $page = $this->backTo(self::PAGE, [$far[5], $far[6]], [$boxId, '01a00000-0000-7000-8000-0000000fffff']);
        self::assertSame([[$far[5], $far[6]], [$boxId]], [self::rowsOf($page), $boxes($page)]);

        // A puzzle that stood alone although its box is full (another order) comes without the box
        self::assertSame([], $boxes($this->backTo(self::PAGE, [$far[2]])));
        self::assertNotSame($boxId, $other);
    }

    /**
     * Somebody else's list, a short one and the switch: there the page has every row, whatever is asked for
     */
    #[TestWith(['everybody', 300, self::PLAYER], 'somebody else')]
    #[TestWith(['nobody', 300, self::OWNER], 'switched off')]
    #[TestWith(['everybody', 299, self::OWNER], 'one puzzle too few')]
    public function testBackAsksInVainWhereThePageHasEveryRow(string $audience, int $puzzles, string $viewer): void
    {
        $this->overrideFeatureFlagEnvValue('COLLECTION_WINDOW', $audience);
        $this->fill($puzzles);
        TestingLogin::asPlayer($this->browser, $viewer);
        $all = self::rowsOf($this->browser->request('GET', self::PAGE));
        self::assertCount($puzzles, $all);

        $page = $this->backTo(self::PAGE, [$all[200]]);
        self::assertSame($all, self::rowsOf($page));
        self::assertCount(0, $page->filter('[data-around-place]'));
    }

    /**
     * "Display" was changed in another window: rows that come later are drawn like those that are there
     */
    public function testLaterRowsFollowTheDisplayOfThePage(): void
    {
        $this->fill(3);
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $id = self::rowsOf($this->browser->request('GET', self::PAGE))[0];
        $asked = CollectionListAnswers::address(self::PAGE) . '/rows?ids=' . $id;
        // Only "My times" writes this on a row
        $showsTimes = fn (string $display): bool => str_contains((string) $this->browser->request('GET', $asked . $display)->outerHtml(), 'data-my-fastest-seconds');

        self::assertFalse($showsTimes(''));
        self::assertTrue($showsTimes('&display=times'));
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE player SET collection_display_mode = 'times' WHERE id = :id", ['id' => self::OWNER]);
        self::assertTrue($showsTimes(''));
        self::assertFalse($showsTimes('&display=off'));
        self::assertTrue($showsTimes('&display=nonsense'), 'A word nobody knows: as the person sees rows now.');
    }

    /**
     * As kept_rows.js asks
     *
     * @param list<string> $puzzles
     * @param list<string> $boxes
     */
    private function backTo(string $address, array $puzzles, array $boxes = []): Crawler
    {
        return $this->backWith($address, json_encode([['of' => 'collection-place', 'ids' => implode('.', $puzzles), 'boxes' => implode('.', $boxes)]], JSON_THROW_ON_ERROR));
    }

    private function backWith(string $address, string $header): Crawler
    {
        $page = $this->browser->request('GET', $address, server: ['HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode($header)]);
        self::assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @return list<string>
     */
    private static function rowsOf(Crawler $page): array
    {
        return $page->filter('#collection-list-container [data-puzzle-id][data-collection-filter-target="item"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-puzzle-id'));
    }

    /**
     * The same puzzles in the player's main collection and, for the player who has one, in the collection they made
     */
    private function fill(int $puzzles, string $owner = self::OWNER): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'public' WHERE id = :id", ['id' => $owner]);
        $database->executeStatement('DELETE FROM collection_item WHERE player_id = :id', ['id' => $owner]);
        $database->executeStatement(
            "WITH copies AS (INSERT INTO puzzle SELECT (json_populate_record(p, json_build_object('id', gen_uuid_v7(), 'ean', null, 'identification_number', null))).* FROM puzzle p, generate_series(1, :count) WHERE p.id = :source RETURNING id),
             lists AS (SELECT CAST(NULL AS uuid) AS id UNION ALL SELECT id FROM collection WHERE id = :made AND player_id = :owner)
             INSERT INTO collection_item (id, player_id, collection_id, puzzle_id, added_at, copies) SELECT gen_uuid_v7(), :owner, lists.id, copies.id, " . TestClock::SQL_NOW . ', 1 FROM copies, lists',
            ['owner' => $owner, 'source' => PuzzleFixture::PUZZLE_500_01, 'count' => $puzzles, 'made' => CollectionFixture::COLLECTION_PUBLIC],
        );
    }
}
