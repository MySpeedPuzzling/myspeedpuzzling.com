<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedCursor;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Home's feed (docs/features/home-feed/phase-2-feed.md): the first page per chip and platform, the
 * next page, Customize feed's autosave (204 / 422), "Show fewer like this" moving one visible setting, "Hide %name%",
 * the beat card's dismiss and stop, the seen beacon (forward only), one caught-up marker across the pages, a guest's
 * 30-second row cache with its read mark - and the statement budget of Home.
 */
final class HomeFeedActionsTest extends WebTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string VIEWER = PlayerFixture::PLAYER_REGULAR;
    private const string IOS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Hotwire Native iOS; MySpeedPuzzling iOS/1.0.0; build/1300; bridge-components: [button tab-links share haptic search overlay link-menu]';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    /**
     * Android's chips switch in place (home_feed_controller.js moves `is-selected`), so every chip carries the check and
     * the CSS shows it on the selected one - printed only in the chip selected by the server, the tick stayed there
     * after a tap (tester report 2026-12-09).
     */
    public function testEveryAndroidChipCarriesTheCheck(): void
    {
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']);

        $crawler = $browser->request('GET', '/en/hub?chip=photos');
        self::assertResponseIsSuccessful();

        $chips = $crawler->filter('.hf-chips-android .hf-chip');
        self::assertGreaterThanOrEqual(6, $chips->count());
        self::assertCount($chips->count(), $crawler->filter('.hf-chips-android .hf-chip .hf-chip-check'));
        self::assertCount(1, $crawler->filter('.hf-chips-android .hf-chip.is-selected[data-chip="photos"]'));
    }

    public function testEveryChipRendersForGuestsPlayersAndTheApps(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);

        foreach (['all', 'following', 'photos', 'records', 'market', 'events'] as $chip) {
            $crawler = $browser->request('GET', '/en/hub?chip=' . $chip);
            self::assertResponseIsSuccessful($chip);
            self::assertCount(1, $crawler->filter('#home-feed [role="feed"]'), $chip);
            self::assertSame('true', $crawler->filter('.hf-chips-bar .hf-chip[data-chip="' . $chip . '"]')->attr('aria-selected'), $chip);
        }

        // A guest's Following: the sign-in card in the list, no ⚙
        $crawler = $browser->request('GET', '/en/hub?chip=following');
        self::assertCount(1, $crawler->filter('#feed-following-empty'));
        self::assertCount(0, $crawler->filter('.hf-customize'));

        TestingLogin::asPlayer($browser, self::VIEWER);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertGreaterThan(0, $crawler->filter('#home-feed article.hf-card')->count());
        self::assertCount(1, $crawler->filter('.hf-customize'));

        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#home-feed[data-live-ignore]'), 'The apps\' held block');
        self::assertCount(0, $crawler->filter('.hf-rail-left'), 'No rails in the apps');
    }

    public function testTheNextPagesComeAsFragments(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($browser, self::VIEWER);

        $crawler = $browser->request('GET', '/en/hub');
        $next = $crawler->filter('.hf-next');

        // Follow the cursors: the 24 h pages, the caught-up marker, then earlier days and the end
        $seen = 0;
        $url = $next->count() > 0 ? $next->attr('data-url') : null;

        while ($url !== null && $seen < 20) {
            $page = $browser->request('GET', (string) $url);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
            $nextPage = $page->filter('.hf-next');
            $url = $nextPage->count() > 0 ? $nextPage->attr('data-url') : null;
            $seen++;
        }

        self::assertLessThan(20, $seen, 'The cursors never end.');

        // A cursor that does not decode is the first page, never an error
        $browser->request('GET', '/en/hub/feed?cursor=garbage');
        self::assertResponseIsSuccessful();
    }

    public function testAGroupsRowsLoadWhenItIsOpened(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        /** @var list<string> $puzzles */
        $puzzles = $container->get(Connection::class)->fetchFirstColumn('SELECT id FROM puzzle ORDER BY id LIMIT 6');
        $timeIds = [];

        // One player's six finishes 5 minutes apart: one session, a busy card
        foreach ($puzzles as $index => $puzzle) {
            $timeIds[] = self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 3000 + $index, 5 + 5 * $index);
        }

        self::backfillHomeFeed($container);
        TestingLogin::asPlayer($browser, self::VIEWER);
        $crawler = $browser->request('GET', '/en/hub');
        $page = (string) $browser->getResponse()->getContent();
        $frame = $crawler->filter('#home-feed article.hf-card-busy details.hf-expand turbo-frame[loading="lazy"]');
        self::assertCount(1, $frame, 'The busy card of 6 finishes has no lazy rows.');
        self::assertCount(0, $frame->filter('a'), 'The rows came with the page.');
        self::assertSame('_top', $frame->attr('target'));
        // One of the two is shown (_home-feed.scss): what the line does closed, and what it does open
        $line = $crawler->filter('#home-feed article.hf-card-busy details.hf-expand > summary');
        self::assertSame('Show all 6 puzzles', $line->filter('.fold-when-closed')->text());
        self::assertSame('Show less', $line->filter('.fold-when-open')->text());

        $this->startCountingQueries($browser);
        $rows = $browser->request('GET', (string) $frame->attr('src'));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        // the profile, the session's remember-me check, settings, the rows + the rows' applause counts and comment
        // summaries (one statement each, phase-3-reactions-share.md "Everywhere") + the viewer's own times on the puzzles: the
        // page has them, this request does not, and without them the puzzle's card would jump (puzzle-card.md "On Home")
        $this->assertQueryCountAtMost($browser, 7, 'a group\'s rows');
        self::assertCount(1, $rows->filter('turbo-frame#' . $frame->attr('id') . '[target="_top"]'));
        self::assertGreaterThanOrEqual(FeedCard::LAZY_MIN_ROWS, $rows->filter('li.hf-compact')->count());

        // Every finish is a row of the busy card (or, on the page, a card of its own)
        $html = (string) $browser->getResponse()->getContent();

        foreach ($timeIds as $timeId) {
            self::assertTrue(str_contains($html, $timeId) || str_contains($page, $timeId), 'A finish is neither a card nor a row.');
        }

        // A made-up list brings nothing, never an error
        $browser->request('GET', '/en/hub/feed/group?type=busy&frame=feed-busy-018d0000-0000-7000-8000-000000000001-rows&rows=garbage.%2F%2F');
        self::assertResponseIsSuccessful();
        self::assertSame(0, substr_count((string) $browser->getResponse()->getContent(), '<li class="hf-compact'));
        $browser->request('GET', '/en/hub/feed/group?type=finish&frame=x&rows=');
        self::assertResponseStatusCodeSame(404);
    }

    public function testCustomizeFeedSavesEachSwitch(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::VIEWER);

        $this->post($browser, '/en/hub/feed/settings/change', ['setting' => 'kind:records', 'value' => 'off', 'script' => '1']);
        self::assertResponseStatusCodeSame(204);
        $this->post($browser, '/en/hub/feed/settings/change', ['setting' => 'kind:nonsense', 'value' => 'off', 'script' => '1']);
        self::assertResponseStatusCodeSame(422);
        $this->post($browser, '/en/hub/feed/settings/change', ['setting' => 'pieces', 'value' => ['under_500', '1500_plus'], 'script' => '1']);
        self::assertResponseStatusCodeSame(204);

        $row = $this->settings();
        self::assertSame(['records' => false], json_decode($row['kinds'], true));
        self::assertSame(['1500_plus', 'under_500'], json_decode($row['piece_buckets'], true));
        self::assertSame(2, (int) $row['settings_version']);

        $crawler = $browser->request('GET', '/en/hub/feed/settings');
        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('input[data-setting="kind:records"]')->attr('checked'));

        $this->post($browser, '/en/hub/feed/settings/reset', []);
        self::assertResponseRedirects();
        self::assertSame('[]', $this->settings()['kinds']);

        // Done: the apps close the sheet and reload Home under it
        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS);
        $this->post($browser, '/en/hub/feed/settings/done', []);
        self::assertResponseRedirects('/refresh_historical_location', 303);
    }

    public function testShowFewerMovesFinishesFromOneStepAndUndoBringsItBack(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::VIEWER);

        $browser->request('POST', '/en/hub/feed/fewer', ['_token' => 'csrf-token', 'step' => 'finishes_from', 'card' => 'feed-card-x'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('action="remove" target="feed-card-x"', $stream);
        self::assertStringContainsString('name="value" value="everyone"', $stream, 'The toast\'s Undo goes back to Everyone');

        // The regular player has a country: Everyone → My country
        self::assertSame('country', $this->settings()['finishes_from']);

        // Without a script: a 303 back to Home, never a 200
        $browser->request('POST', '/en/hub/feed/fewer', ['_token' => 'csrf-token', 'step' => 'records'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects(expectedCode: 303);
        self::assertSame(['records' => false], json_decode($this->settings()['kinds'], true));
    }

    public function testHidePlayerByTheCardAndShowAgain(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE]);
        TestingLogin::asPlayer($browser, self::VIEWER);

        $eventId = self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT id FROM feed_event WHERE actor_id = :actor AND kind = 'finish' LIMIT 1",
            ['actor' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        self::assertIsString($eventId);

        $this->post($browser, '/en/hub/feed/hide', ['event' => $eventId, 'card' => 'feed-card-' . $eventId, 'name' => 'Sarah']);
        self::assertSame([PlayerFixture::PLAYER_WITH_STRIPE], json_decode($this->settings()['hidden_player_ids'], true));

        $browser->request('GET', '/en/hub/feed?chip=all');
        self::assertStringNotContainsString('Sarah Williams', (string) $browser->getResponse()->getContent(), 'A hidden player still in the feed');

        // "Customize feed" names them without a link: a tap on the name must not leave the window
        $row = $browser->request('GET', '/en/hub/feed/settings')->filter('.hf-hidden-list .hf-settings-row');
        self::assertStringContainsString('Sarah Williams', $row->filter('span.hf-name')->text());
        self::assertCount(0, $row->filter('a'));

        $this->post($browser, '/en/hub/feed/show', ['position' => '0', 'back' => 'settings']);
        self::assertSame([], json_decode($this->settings()['hidden_player_ids'], true));
    }

    public function testSeenMovesForwardOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::VIEWER);
        $later = rtrim(strtr(base64_encode('2026-10-14 11:00:00.000000|018d0000-0000-0000-0000-0000000000aa'), '+/', '-_'), '=');
        $earlier = rtrim(strtr(base64_encode('2026-10-14 09:00:00.000000|018d0000-0000-0000-0000-0000000000aa'), '+/', '-_'), '=');

        $this->post($browser, '/en/hub/feed/seen', ['top' => $later]);
        self::assertResponseStatusCodeSame(204);
        $this->post($browser, '/en/hub/feed/seen', ['top' => $earlier]);

        self::assertSame('2026-10-14 11:00:00', $this->settings()['seen_until_at']);
    }

    public function testTheBeatCardDismissesAndStops(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var string $puzzle */
        $puzzle = $database->fetchOne('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 1');
        self::insertFeedTime($container, self::VIEWER, $puzzle, 5000, 60 * 24 * 3);
        $faster = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzle, 4000, 60);
        self::backfillHomeFeed($container);
        /** @var string $eventId */
        $eventId = $database->fetchOne('SELECT id FROM feed_event WHERE solving_time_id = :id', ['id' => $faster]);

        TestingLogin::asPlayer($browser, self::VIEWER);
        $browser->request('GET', '/en/hub');
        self::assertStringContainsString('feed-beat-' . $eventId, (string) $browser->getResponse()->getContent(), 'No beat card - nothing to dismiss.');

        // Dismiss: the card turns into "Stop showing these?", and it is gone for good
        $browser->request('POST', '/en/hub/feed/beaten/dismiss', ['_token' => 'csrf-token', 'event' => $eventId, 'card' => 'feed-beat-' . $eventId], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('target="feed-beat-' . $eventId . '"', (string) $browser->getResponse()->getContent());
        self::assertArrayHasKey($eventId, (array) json_decode($this->settings()['dismissed_beaten'], true));
        $browser->request('GET', '/en/hub');
        self::assertStringNotContainsString('feed-beat-' . $eventId, (string) $browser->getResponse()->getContent(), 'A dismissed beat card is back.');

        // "Stop showing these?" switches off the setting Customize feed shows
        $this->post($browser, '/en/hub/feed/beaten/stop', ['card' => 'feed-beat-' . $eventId]);
        self::assertSame(['beat_your_time' => false], json_decode($this->settings()['kinds'], true));
    }

    public function testOneCaughtUpMarkerAcrossThePages(): void
    {
        $browser = self::createClient();
        // Rows 30 and 80 minutes ago; the viewer was last here 60 minutes ago
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);
        $seen = TestClock::now()->modify('-60 minutes');
        TestingLogin::asPlayer($browser, self::VIEWER);

        $markers = 0;
        $url = '/en/hub/feed?chip=all&seen=' . $seen->format('U');
        $pages = 0;

        while ($url !== null && $pages < 20) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $markers += $crawler->filter('#feed-caught-up')->count();
            $next = $crawler->filter('.hf-next');
            $url = $next->count() > 0 ? (string) $next->attr('data-url') : null;
            $pages++;
        }

        self::assertSame(1, $markers, 'Exactly one caught-up marker over all pages (D-merge).');

        // A next page whose first card is at or under the mark, after pages that were all newer: the marker on top
        $reader = self::getContainer()->get(HomeFeedReader::class);
        $page = $reader->page(null, FeedChip::All, new FeedCursor(TestClock::now()->modify('-50 minutes'), 'ffffffff-ffff-ffff-ffff-ffffffffffff'), new FeedPreferences(), $seen);
        self::assertNotEmpty($page->cards);
        self::assertSame(FeedCard::CAUGHT_UP, $page->cards[0]->type);
        self::assertTrue($page->markerSettled);

        // Placed on an earlier page: never again
        $again = $reader->page(null, FeedChip::All, new FeedCursor(TestClock::now()->modify('-50 minutes'), 'ffffffff-ffff-ffff-ffff-ffffffffffff'), new FeedPreferences(), $seen, markerSettled: true);
        self::assertSame([], array_filter($again->cards, static fn (FeedCard $card): bool => $card->type === FeedCard::CAUGHT_UP));
    }

    public function testNothingNewSinceTheLastVisit(): void
    {
        $browser = self::createClient();
        // Rows 30 and 80 minutes ago
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);
        TestingLogin::asPlayer($browser, self::VIEWER);
        $database = self::getContainer()->get(Connection::class);

        // Last here 60 minutes ago: the newer card on top, the marker under it, no "Nothing new"
        $this->post($browser, '/en/hub/feed/seen', ['top' => rtrim(strtr(base64_encode(TestClock::now()->modify('-60 minutes')->format('Y-m-d H:i:s.u') . '|018d0000-0000-0000-0000-0000000000aa'), '+/', '-_'), '=')]);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertCount(1, $crawler->filter('#feed-caught-up'));
        self::assertCount(0, $crawler->filter('.hf-nothing-new'));

        // Seen everything (a refresh after the 2-second mark): the calm line, no marker, and a reload from the top
        // (the pill, a chip back to All) places none either
        $database->executeStatement('UPDATE feed_settings SET seen_until_at = ' . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE player_id = :player", ['player' => self::VIEWER]);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertCount(1, $crawler->filter('.hf-nothing-new'), 'No "Nothing new since your last visit" line.');
        self::assertCount(0, $crawler->filter('#feed-caught-up'), 'A marker although nothing is new.');
        self::assertCount(0, $crawler->filter('.hf-since-lead'), 'The "Since" line and "Nothing new" together.');
        self::assertSame('done', $crawler->filter('[data-home-feed-seen-value]')->attr('data-home-feed-seen-value'));

        $crawler = $browser->request('GET', '/en/hub/feed?chip=all&seen=done');
        self::assertCount(0, $crawler->filter('#feed-caught-up'));

        // Chile's first zone by name is younger than the ICU of many servers, and a formatter throws for it: the time of
        // the last visit is printed all the same (WEB-K5)
        $database->executeStatement("UPDATE player SET country = 'cl', timezone = NULL WHERE id = :player", ['player' => self::VIEWER]);
        $database->executeStatement('UPDATE feed_settings SET seen_until_at = ' . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE player_id = :player", ['player' => self::VIEWER]);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/\d{2}:\d{2}/', $crawler->filter('.hf-nothing-new-when')->text());
    }

    public function testAGuestsRowsAreCachedWithTheirReadMark(): void
    {
        // One kernel, no requests: the test client resets the array cache between requests
        $this->overrideFeatureFlagEnv('HOME_FEED_GUEST_CACHE', true);
        self::bootKernel();
        $container = self::getContainer();
        self::seedHomeFeed($container, [PlayerFixture::PLAYER_WITH_STRIPE]);
        $reader = $container->get(HomeFeedReader::class);

        $first = $reader->page(null, FeedChip::All, null, new FeedPreferences(), null);
        self::assertNotNull($first->topCursor);
        self::assertNotEmpty($first->cards);

        // Read again: from the cache, with the mark it was read with
        $container->get(Connection::class)->executeStatement("UPDATE feed_event SET weight = weight WHERE kind = 'finish'");
        $second = $reader->page(null, FeedChip::All, null, new FeedPreferences(), null);
        self::assertNotNull($second->topCursor);
        self::assertSame($first->topCursor->id, $second->topCursor->id, 'The cached rows keep the mark they were read with.');

        // A row written after that reading, with an older moment: the pill counts it, although the list came from the cache
        $container->get(Connection::class)->executeStatement(
            "INSERT INTO feed_event (id, kind, dedupe_key, occurred_at, actor_id, participant_ids, actor_country, competition_id, solving_time_id, listing_id, competition_round_id, pieces_count, weight, facts, created_at)
            SELECT gen_uuid_v7(), kind, dedupe_key || ':later', occurred_at - INTERVAL '5 minutes', actor_id, participant_ids, actor_country, competition_id, solving_time_id, listing_id, competition_round_id, pieces_count, weight, facts, created_at
            FROM feed_event WHERE kind = 'finish' AND actor_id = :actor LIMIT 1",
            ['actor' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        self::assertSame(1, $reader->newerCount(null, FeedChip::All, $second->topCursor, new FeedPreferences()), 'A row written late with an older moment is not counted as new.');
    }

    public function testMembersSeeTheDifficultyAndSkillTiersInTwoStatements(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);

        // A non-member (the old Recent activity's rule): neither, and nothing is read for them
        TestingLogin::asPlayer($browser, self::VIEWER);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#hf-list .diff-corner'));
        self::assertCount(0, $crawler->filter('#hf-list .hf-skill'));

        // A member: a corner on every puzzle picture and the tier icons, at most two statements more than a non-member
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('#hf-list .diff-corner')->count());
        self::assertGreaterThan(0, $crawler->filter('#hf-list .hf-skill')->count());
        // + 2 since 2026-12-11: the Puzzled 2026 menu row's solve check and the Hub entry card's dismissed-hint lookup
        $this->assertQueryCountAtMost($browser, 18, 'Home with the feed, a member (+ difficulty and skill tiers)');
    }

    public function testHomeOpensOnTheChipThePlayerLastPicked(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);
        TestingLogin::asPlayer($browser, self::VIEWER);

        // Never picked: All
        $crawler = $browser->request('GET', '/en/hub');
        self::assertSame('all', $crawler->filter('[data-home-feed-chip-value]')->attr('data-home-feed-chip-value'));

        // A tap on Following is saved (not a Customize change: the apps' held list is not reloaded for it)
        $this->post($browser, '/en/hub/feed/settings/change', ['setting' => 'chip', 'value' => 'following', 'script' => '1']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('following', $this->settings()['last_chip']);
        self::assertSame('0', (string) $this->settings()['settings_version']);

        // Home opens on it, rendered by the server; an explicit ?chip= still wins for that visit
        $crawler = $browser->request('GET', '/en/hub');
        self::assertSame('following', $crawler->filter('[data-home-feed-chip-value]')->attr('data-home-feed-chip-value'));
        self::assertSame('true', $crawler->filter('.hf-chips-bar .hf-chip[data-chip="following"]')->attr('aria-selected'));
        $crawler = $browser->request('GET', '/en/hub?chip=all');
        self::assertSame('all', $crawler->filter('[data-home-feed-chip-value]')->attr('data-home-feed-chip-value'));

        // Back to All: saved as no chip
        $this->post($browser, '/en/hub/feed/settings/change', ['setting' => 'chip', 'value' => 'all', 'script' => '1']);
        self::assertSame('', $this->settings()['last_chip']);

        // A made-up chip is refused
        $this->post($browser, '/en/hub/feed/settings/change', ['setting' => 'chip', 'value' => 'nope', 'script' => '1']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testHomeStatementBudget(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);

        // Guest: the rows (+ the rail's cached numbers on the first request only) + the page's applause counts and
        // comment summaries (one statement each - ResultSocialQueryBudgetTest, ResultCommentsQueryBudgetTest)
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, 4, 'Home with the feed, guest');

        TestingLogin::asPlayer($browser, self::VIEWER);
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        // today's signed-in Home + settings, the window's rows, the viewer's lists, the page's rows, beat your time,
        // since (the ranking, docs/features/home-feed/ranking.md: 11 measured) + the page's applause counts and comment
        // summaries
        // + 2 since 2026-12-11: the Puzzled 2026 menu row's solve check and the Hub entry card's dismissed-hint lookup
        $this->assertQueryCountAtMost($browser, 15, 'Home with the feed, signed in');

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub/feed?chip=market');
        $this->assertQueryCountAtMost($browser, 4, 'a next page');

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub/feed/new-count?after=' . rtrim(strtr(base64_encode('2026-10-14 11:00:00.000000|018d0000-0000-0000-0000-0000000000aa'), '+/', '-_'), '='));
        // the profile, the session's remember-me check, settings, one count
        $this->assertQueryCountAtMost($browser, 4, 'the "↑ N new" poll');
    }

    /**
     * @param array<string, string|list<string>> $body
     */
    private function post(KernelBrowser $browser, string $url, array $body): void
    {
        $browser->request('POST', $url, ['_token' => 'csrf-token', ...$body], server: ['HTTP_ORIGIN' => 'http://localhost']);
    }

    /**
     * @return array<string, string>
     */
    private function settings(): array
    {
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT * FROM feed_settings WHERE player_id = :player',
            ['player' => self::VIEWER],
        );
        self::assertIsArray($row);

        return array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $row);
    }
}
