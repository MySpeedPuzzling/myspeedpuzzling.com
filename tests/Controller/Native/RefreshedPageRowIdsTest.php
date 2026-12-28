<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\PopularPuzzlesSeeding;
use SpeedPuzzling\Web\Tests\SpotlightSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TimesBoardOnScreen;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The lists of the pages the apps refresh in place (class B, native-chrome.md "Page cache, stage B") key their rows by
 * an id: the morph (Idiomorph - Turbo's outside Live Components, the library's own inside) matches rows by id, else by
 * position - a row that arrives above would rewrite every row below it instead of being inserted, and what the player
 * looked at would change under the anchor. Ids must be unique on the whole page, its lazy components included.
 */
final class RefreshedPageRowIdsTest extends WebTestCase
{
    use HomeFeedSeeding;
    use InteractsWithLiveComponents;
    use LeaderboardSeeding;
    use PopularPuzzlesSeeding;
    use SpotlightSeeding;

    private const string IOS_CURRENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1191; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar nav-badges share haptic system-browser]';

    /**
     * Home is the catch-up feed (docs/features/home-feed/phase-2-feed.md): its list is the apps' held block - never
     * morphed, new cards come only through "↑ N new" - and every card carries its own id, unique on the page.
     */
    public function testTheHubsFeedKeysItsCards(): void
    {
        $browser = $this->signedIn();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
        $page = $this->page($browser, '/en/hub');

        $crawler = new Crawler($page);
        self::assertCount(1, $crawler->filter('#home-feed[data-live-ignore]'));
        $ids = $crawler->filter('#home-feed .hf-card')->each(static fn (Crawler $card): string => (string) $card->attr('id'));
        self::assertNotSame([], $ids);
        self::assertNotContains('', $ids, 'a feed card without an id');
        self::assertSame($ids, array_values(array_unique($ids)), 'feed card ids used twice');
    }

    public function testTheProfilesResultsKeyTheirRows(): void
    {
        $browser = $this->signedIn();

        foreach (['/en/player-profile/' => 'tr[id^="activity-"]', '/en/player-results/' => 'tr[id^="solved-solo-"]'] as $address => $rows) {
            $page = $this->page($browser, $address . PlayerFixture::PLAYER_REGULAR);

            self::assertGreaterThan(0, new Crawler($page)->filter($rows)->count(), $address);
            $this->assertRowLinksHaveIds($page);
            $this->assertUniqueIds($page, $address);
        }

        // Pairs (teams take the same expression - the fixtures have no team result): one row per puzzle and pair, keyed by
        // both (the time id where no team is known)
        foreach (['duo' => 'duo'] as $category => $prefix) {
            $rows = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR, 'category' => $category], $browser)->render()->toString();
            $keyed = new Crawler($rows)->filter('tr[id^="solved-' . $prefix . '-"]');
            self::assertGreaterThan(0, $keyed->count(), "the {$prefix} results");
            foreach ($keyed as $row) {
                self::assertInstanceOf(\DOMElement::class, $row);
                self::assertMatchesRegularExpression('/^solved-' . $prefix . '-[0-9a-f-]{36}-[0-9a-f-]{36}$/', $row->getAttribute('id'));
            }
            $this->assertUniqueIds($rows, $prefix);
        }
    }

    public function testThePuzzlePageAndThePuzzlersKeyTheirRows(): void
    {
        $browser = $this->signedIn();

        $puzzle = $this->page($browser, '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        $this->assertRowLinksHaveIds($puzzle);
        $this->assertUniqueIds($puzzle, 'puzzle detail');

        // The Puzzlers page lists only what the 15-minute recalculation wrote (docs/features/players-page/README.md)
        $this->recalculateCommunityStats();
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_REGULAR, ['solves7d' => 5, 'solves30d' => 5, 'solves_last_month' => 5, 'favorites_count' => 3, 'solved_total' => 9]);
        $players = $this->page($browser, '/en/puzzlers');
        self::assertGreaterThan(0, new Crawler($players)->filter('.community-most-active-list > li')->count(), 'Most active');
        self::assertGreaterThan(0, new Crawler($players)->filter('.community-people-list > li')->count(), 'People');
        self::assertGreaterThan(0, new Crawler($players)->filter('.community-fact')->count(), 'the facts');
        foreach (new Crawler($players)->filter('.community-most-active-list > li, .community-people-list > li, .community-fact, .players-suggestions-list > li, .players-tiles > li, .players-countries-table tbody tr, .players-cup-table tbody tr') as $row) {
            self::assertInstanceOf(\DOMElement::class, $row);
            self::assertNotSame('', $row->getAttribute('id'), 'a row of the Puzzlers page without an id');
        }
        $this->assertUniqueIds($players, 'puzzlers');
    }

    /**
     * The puzzle list's starting view (docs/features/puzzle-overview/popular-puzzles.md): the popular rows keyed by the
     * puzzle (`puzzle-list-item-<id>`, the list's own), the strips' cards by strip + puzzle (a puzzle is in the list and
     * in a strip at once), the events by kind + id
     */
    public function testThePuzzleListsStartingViewKeysItsRowsAndCards(): void
    {
        $browser = $this->signedIn();
        self::quietFixtures();
        self::clearPopularCache();
        self::seedPopularWeek();

        try {
            $html = $this->page($browser, '/en/puzzle');
            $crawler = new Crawler($html);
            self::assertCount(10, $crawler->filter('[data-popular-window] > [id^="puzzle-list-item-"]'));

            foreach ($crawler->filter('.popular-card, .popular-event-card') as $card) {
                self::assertInstanceOf(\DOMElement::class, $card);
                self::assertMatchesRegularExpression('/^popular-(trending|event-competition|event-series)-[0-9a-f-]{36}$/', $card->getAttribute('id'));
            }

            self::assertCount(4, $crawler->filter('.popular-card'), 'Trending, 4 cards');
            $this->assertUniqueIds($html, 'puzzle list');
        } finally {
            self::clearPopularCache();
        }
    }

    /**
     * Messages (class B since 2026-12-06): rows keyed by the conversation; in the apps a tap reads the conversation at once
     * (conversation_list_controller.js readOnTap) - unread marks the action can take away; the web gets the ids only
     */
    public function testTheMessagesListKeysItsRowsAndReadsATapAtOnceInTheApps(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $page = $this->page($browser, '/en/messages');
        $rows = new Crawler($page)->filter('[id^="conversation-"].list-group-item');

        self::assertGreaterThan(0, $rows->count());
        // Only an accepted conversation is read by opening it: a pending one (its "Pending" label) keeps its marks
        foreach ($rows as $row) {
            $item = new Crawler($row);
            $pending = $item->filter('[data-testid="conversation-pending"]')->count() > 0;
            self::assertCount($pending ? 0 : 1, $item->filter('a.stretched-link[data-action="conversation-list#readOnTap"]'), (string) $item->attr('id'));
            // The row's link has no words of its own: VoiceOver and TalkBack read the name and the last message
            foreach (explode(' ', (string) $item->filter('a.stretched-link')->attr('aria-labelledby')) as $wordsId) {
                self::assertNotSame('', $item->filter('#' . $wordsId)->text());
            }
            if ($pending) {
                self::assertCount(0, $item->filter('[data-unread], [data-unread-badge]'));
            }
        }
        foreach ($rows->filter('.conversation-unread') as $unread) {
            self::assertGreaterThan(0, new Crawler($unread)->filter('[data-unread]')->count(), 'an unread row the tap can mark read');
            self::assertCount(1, new Crawler($unread)->filter('.conversation-row-head > .conversation-row-when > [data-unread-badge]'), 'the unread mark stands at the end of the name\'s line');
        }
        $ids = $rows->each(static fn (Crawler $row): string => (string) $row->attr('id'));
        self::assertSame($ids, array_values(array_unique($ids)), 'messages: row ids used twice');

        // The Requests and Ignored tabs' cards are keyed too
        self::assertGreaterThan(0, new Crawler($this->page($browser, '/en/messages?tab=requests'))->filter('[id^="request-"]')->count());
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::assertGreaterThan(0, new Crawler($this->page($browser, '/en/messages?tab=ignored'))->filter('[id^="ignored-"]')->count());

        // A conversation the player started, not accepted yet (the pending pill): opening it reads nothing - no read on tap
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $pending = new Crawler($this->page($browser, '/en/messages'))->filter('[id^="conversation-"].list-group-item')
            ->reduce(static fn (Crawler $row): bool => $row->filter('[data-testid="conversation-pending"]')->count() > 0);
        self::assertGreaterThan(0, $pending->count(), 'the fixtures have a pending conversation to check');
        self::assertCount(0, $pending->filter('[data-action~="conversation-list#readOnTap"], [data-unread], [data-unread-badge]'));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/messages', server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        $web = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('readOnTap', $web);
        self::assertStringNotContainsString('data-unread', $web);
        self::assertGreaterThan(0, new Crawler($web)->filter('[id^="conversation-"].list-group-item')->count());
    }

    /**
     * A full Times board (class B since 2026-12-07): its rows keyed by the time (the viewer's own by the "Jump to me"
     * anchor), unique also with every row its reveals brought - a held board is never re-rendered, but the page around it
     * is morphed, and a board with nothing revealed is re-rendered by the library's morph
     */
    public function testAFullTimesBoardKeysItsRowsAlsoTheRevealedOnes(): void
    {
        $browser = self::createClient();
        // 30 solvers faster than every fixture time: John Doe (28:20) stands below the first 25 rows - the gap row
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 30, firstSeconds: 100);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $page = $this->page($browser, '/en/ladder/solo/500-pieces');

        $this->assertRowLinksHaveIds($page);
        $this->assertUniqueIds($page, 'full board');

        $board = new TimesBoardOnScreen(new Crawler($page, 'http://localhost/')->filter('[data-live-name-value="LadderTable"]'));
        self::assertTrue($board->hasGapRow(), 'the seeded board has a gap row to reveal');
        $board->revealAll($browser);
        $rows = $board->table()->filter('tr[data-controller~="row-link"]');
        self::assertGreaterThan(30, $rows->count());
        $ids = $rows->each(static fn (Crawler $row): string => (string) $row->attr('id'));
        self::assertNotContains('', $ids, 'a revealed row without an id');
        self::assertSame($ids, array_values(array_unique($ids)), 'full board with revealed rows: row ids used twice');
    }

    private function signedIn(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        return $browser;
    }

    private function page(KernelBrowser $browser, string $url): string
    {
        $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);
        self::assertResponseIsSuccessful($url);

        return (string) $browser->getResponse()->getContent();
    }

    private function assertRowLinksHaveIds(string $html): void
    {
        $rows = new Crawler($html)->filter('tr[data-controller~="row-link"]');
        self::assertGreaterThan(0, $rows->count());

        foreach ($rows as $row) {
            self::assertInstanceOf(\DOMElement::class, $row);
            self::assertNotSame('', $row->getAttribute('id'), 'a result row without an id: ' . substr((string) $row->textContent, 0, 80));
        }
    }

    /**
     * The rows' ids (tr / li): a row id twice on one page and the morph matches the wrong row (other ids - form controls
     * repeated by several components - are another matter)
     */
    private function assertUniqueIds(string $html, string $label): void
    {
        preg_match_all('/<(?:tr|li)\b[^>]*\sid="([^"]+)"/', $html, $matches);
        $counts = array_count_values($matches[1]);
        $duplicates = array_keys(array_filter($counts, static fn (int $count): bool => $count > 1));

        self::assertNotSame([], $matches[1], $label);
        self::assertSame([], $duplicates, "{$label}: row ids used twice");
    }
}
