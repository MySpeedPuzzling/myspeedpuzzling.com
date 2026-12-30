<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Services\CollectionWindow;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Tests\CollectionListAnswers;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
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

        self::assertCount(0, $page->filter('.page-head--dots-beside'), 'The owner has buttons, in a row of their own');

        // The browser cannot print it: a page of its own can, on the web alone
        $print = $page->filter('form[data-action="submit->collection-filter#listToPrint"][target="_blank"][data-turbo="false"]');
        self::assertMatchesRegularExpression('~^/en/(collection/' . CollectionFixture::COLLECTION_PUBLIC . '/print|main-collection-print/[0-9a-f-]{36})$~', (string) $print->attr('action'));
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
     * The list of somebody else, or of a club: the same page with its first rows, by a switch of its own - and nothing in it that is
     * the owner's alone
     *
     * @param non-empty-string $address
     */
    #[TestWith(['admins', self::PLAYERS_PAGE, self::OWNER], 'for admins: an admin, all that somebody owns')]
    #[TestWith(['admins', self::PLAYERS_COLLECTION, self::OWNER], 'for admins: an admin, a collection somebody made')]
    #[TestWith([null, self::PLAYERS_PAGE, PlayerFixture::PLAYER_REGULAR], 'as the site is set up: a player')]
    #[TestWith([null, self::PLAYERS_COLLECTION, null], 'as the site is set up: a guest')]
    #[TestWith(['everybody', self::PLAYERS_COLLECTION, null, true], 'a guest, a collection of a club')]
    #[TestWith(['everybody', self::PLAYERS_COLLECTION, PlayerFixture::PLAYER_REGULAR, true], 'a player, a collection of a club')]
    public function testABigCollectionOfSomebodyElseComesWithItsFirstRows(null|string $audience, string $address, null|string $viewer, bool $isOfAClub = false): void
    {
        if ($audience !== null) {
            $this->overrideFeatureFlagEnvValue('VISITOR_COLLECTION_WINDOW', $audience);
        }

        $this->overrideFeatureFlagEnvValue('COLLECTION_WINDOW', 'nobody');
        $this->fill(CollectionWindow::FROM, self::PLAYER);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE collection_item SET comment = 'Wombat shelf', copies = 3 WHERE player_id = :id", ['id' => self::PLAYER]);

        if ($isOfAClub) {
            $database->executeStatement('UPDATE collection SET organization_id = :club WHERE id = :id', ['club' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => CollectionFixture::COLLECTION_PUBLIC]);
        }

        if ($viewer !== null) {
            TestingLogin::asPlayer($this->browser, $viewer);
        }

        $page = $this->browser->request('GET', $address);

        self::assertResponseIsSuccessful();
        self::assertCount(50, self::rowsOf($page));
        self::assertSame('300 puzzles', $page->filter('#collection-count')->text());
        $list = $page->filter('[data-controller~="collection-filter"]');
        self::assertSame(CollectionListAnswers::address($address) . '/data.json', $list->attr('data-collection-filter-data-url-value'));
        self::assertSame(['index, follow'], $page->filter('meta[name="robots"]')->extract(['content']));

        // Without the script, and for a search engine: links it may follow lead through all rows
        $more = $page->filter('[data-collection-filter-target="end"]:not([hidden]) a[data-show-more-target="button"]');
        self::assertSame([[$address . '?part=2', '']], $more->extract(['href', 'rel']));
        $seen = [self::rowsOf($page)];

        for ($part = 2; $part <= 6; $part++) {
            $next = $this->browser->request('GET', $address . '?part=' . $part);
            $seen[] = self::rowsOf($next);
            self::assertCount(0, $next->filter('.page-numbers-arrow[rel~="nofollow"], .filter-place, [data-collection-filter-data-url-value]'));
            self::assertSame(['noindex, follow'], $next->filter('meta[name="robots"]')->extract(['content']));
        }

        self::assertCount(300, array_unique(array_merge(...$seen)));

        // The browser cannot print it: "Print the list" can, behind a ⋯ that has nothing else - on the web alone
        self::assertCount(1, $page->filter('.page-head-buttons .dropdown-menu > li'));
        self::assertCount(1, $page->filter('.page-head.page-head--dots-beside'), "In the title's own line on a phone");
        $print = $page->filter('.page-head-buttons .dropdown-menu form')->form();
        self::assertSame(CollectionListAnswers::printAddress($address), (string) parse_url($print->getUri(), PHP_URL_PATH));
        $paper = $this->browser->submit($print);
        self::assertResponseIsSuccessful();
        self::assertCount(300, $paper->filter('li[data-puzzle-id]'));
        self::assertStringNotContainsString('Wombat', $paper->html(), 'The comments are on the owner\'s paper alone.');
        self::assertCount(0, $this->browser->request('GET', $address, server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)'])->filter('[data-testid="collection-print-link"], .d-print-block'));
    }

    /**
     * A guest's page may be kept for others: it is the same whoever looked before, and nothing of a signed-in viewer - or of one
     * reader's place on it - may ever be kept
     */
    public function testNothingOfAViewerIsKeptForTheNext(): void
    {
        $this->overrideFeatureFlagEnvValue('VISITOR_COLLECTION_WINDOW', 'everybody');
        $this->fill(CollectionWindow::FROM, self::PLAYER);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET solved_puzzles_visibility = 'private' WHERE id = :id", ['id' => self::PLAYER]);
        $first = self::rowsOf($this->browser->request('GET', self::PLAYERS_PAGE))[0];

        // The two have something of their own to say about the first row
        foreach ([[PlayerFixture::PLAYER_REGULAR, 7201], [self::OWNER, 7202]] as [$player, $seconds]) {
            $database->executeStatement(
                'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified) VALUES (gen_uuid_v7(), :player, :puzzle, :seconds, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', true)',
                ['player' => $player, 'puzzle' => $first, 'seconds' => $seconds],
            );
        }

        $list = CollectionListAnswers::address(self::PLAYERS_PAGE);
        $addresses = [self::PLAYERS_PAGE, self::PLAYERS_PAGE . '?part=2', $list . '/data.json', $list . '/rows?ids=' . $first, (string) CollectionListAnswers::printAddress(self::PLAYERS_PAGE)];
        /** @return array<string, array{string, bool}> */
        $answers = function (null|string $viewer) use ($addresses): array {
            $this->browser->restart();

            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            $said = [];

            foreach ($addresses as $address) {
                $this->browser->request('GET', $address);
                self::assertResponseIsSuccessful($address);
                $response = $this->browser->getResponse();
                // All but the second it was drawn in
                $said[$address] = [(string) preg_replace('~(name="msp-rendered-at" content=")\d+~', '$1', (string) $response->getContent()), $response->headers->hasCacheControlDirective('public') || $response->headers->hasCacheControlDirective('s-maxage')];
            }

            return $said;
        };

        $guest = $answers(null);
        self::assertSame([self::PLAYERS_PAGE, self::PLAYERS_PAGE . '?part=2'], self::keptForOthers($guest), 'The pages of a guest alone may be kept.');

        $regular = $answers(PlayerFixture::PLAYER_REGULAR);
        $admin = $answers(self::OWNER);

        foreach ([$regular, $admin] as $viewers) {
            self::assertSame([], self::keptForOthers($viewers));
        }

        // The control: each of them reads something else
        $data = $list . '/data.json';
        self::assertStringContainsString('"solved":"1', $regular[$data][0]);
        self::assertStringNotContainsString('"solved"', $guest[$data][0]);
        self::assertNotSame($regular[self::PLAYERS_PAGE][0], $admin[self::PLAYERS_PAGE][0]);

        // Back with a guest: the rows around their place, for them alone
        $this->browser->restart();
        $far = self::rowsOf($this->browser->request('GET', self::PLAYERS_PAGE . '?part=4'));
        self::assertSame([$far[3]], self::rowsOf($this->backTo(self::PLAYERS_PAGE, [$far[3]])));
        self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($this->browser->getResponse()->headers->hasCacheControlDirective('public'));

        self::assertSame($guest, $answers(null), 'What a guest gets hangs on nobody who looked before.');
    }

    /**
     * @param null|string $audience What the switch of this viewer says; the other one is on for everybody, and is not asked
     * @param non-empty-string $address
     */
    #[TestWith(['admins', 300, self::PLAYER, self::PLAYERS_PAGE, self::PLAYER], 'a player who is no admin')]
    #[TestWith(['admins', 300, self::PLAYER, self::PLAYERS_COLLECTION, self::PLAYER], 'a player who is no admin, a collection they made')]
    #[TestWith([null, 299, self::OWNER, self::PAGE, self::OWNER], 'one puzzle too few')]
    #[TestWith(['nobody', 300, self::OWNER, self::PAGE, self::OWNER], 'switched off')]
    #[TestWith(['a word nobody knows', 300, self::OWNER, self::PAGE, self::OWNER], 'a mistake in the setting')]
    #[TestWith(['admins', 300, self::OWNER, self::PAGE, PlayerFixture::PLAYER_REGULAR], 'for admins: somebody else')]
    #[TestWith(['admins', 300, self::OWNER, self::PAGE, null], 'for admins: a guest')]
    #[TestWith(['nobody', 300, self::PLAYER, self::PLAYERS_PAGE, self::OWNER], 'switched off for others: an admin')]
    #[TestWith(['everybody', 299, self::OWNER, self::PAGE, null], 'one puzzle too few: a guest')]
    public function testEverybodyElseHasEveryRowInThePage(null|string $audience, int $puzzles, string $owner, string $address, null|string $viewer): void
    {
        [$asked, $other] = $owner === $viewer ? ['COLLECTION_WINDOW', 'VISITOR_COLLECTION_WINDOW'] : ['VISITOR_COLLECTION_WINDOW', 'COLLECTION_WINDOW'];
        $this->overrideFeatureFlagEnvValue($other, 'everybody');

        if ($audience !== null) {
            $this->overrideFeatureFlagEnvValue($asked, $audience);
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
     * A switch that is off, for the owner or for somebody else, and a short list: there the page has every row, whatever is asked for
     */
    #[TestWith(['everybody', 300, self::PLAYER], 'switched off for somebody else')]
    #[TestWith(['nobody', 300, self::OWNER], 'switched off')]
    #[TestWith(['everybody', 299, self::OWNER], 'one puzzle too few')]
    public function testBackAsksInVainWhereThePageHasEveryRow(string $audience, int $puzzles, string $viewer): void
    {
        $this->overrideFeatureFlagEnvValue('COLLECTION_WINDOW', $audience);
        $this->overrideFeatureFlagEnvValue('VISITOR_COLLECTION_WINDOW', 'nobody');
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

    /**
     * @param array<string, array{string, bool}> $answers address => what it says and whether a shared cache may keep it
     * @return list<string>
     */
    private static function keptForOthers(array $answers): array
    {
        return array_keys(array_filter($answers, static fn (array $answer): bool => $answer[1]));
    }
}
