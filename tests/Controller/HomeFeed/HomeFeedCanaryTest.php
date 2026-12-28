<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use SpeedPuzzling\Web\MessageHandler\BackfillFeedEventsHandler;
use SpeedPuzzling\Web\MessageHandler\RecordRoundResultsInFeedWhenPublished;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\FeedCursor;
use SpeedPuzzling\Web\Value\FeedRowIds;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The read-side rules on every surface of Home's feed (docs/features/home-feed/phase-2-feed.md "Read-side rules and
 * canary tests"; the BlocklistCanaryTest / PrivateProfileCanaryTest pattern for pages that need a log):
 * - a blocked player is nowhere for the blocker - Home, every chip's page, the new-items fragment, an earlier day -
 *   while a bystander who follows them sees them (else the page proves nothing); the same with the block the other way;
 * - "Someone was faster than you": blocked, private, muted players and players faster before never make a card;
 * - a private member of somebody else's pair is masked, with no id - also when the pair finished one puzzle again and again;
 * - a draft event's round is gone (shown while public);
 * - a private player is named only to the player on her allow list; for anybody else neither her name nor her id is
 *   anywhere in the HTML (memory: masked rows carry no player id);
 * - a time marked as needing verification is gone from the feed at once (read-time filter);
 * - Customize feed → Hidden players leaves out a player blocked either way and masks one who became private.
 * - the question card (puzzle Q&A): a private asker masked with no id, gone with a block either way or a feed mute.
 */
final class HomeFeedCanaryTest extends WebTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;

    private const string BLOCKER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string BLOCKED = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string BLOCKED_NAME = 'Sarah Williams';
    private const string BYSTANDER = PlayerFixture::PLAYER_ADMIN;
    private const string PRIVATE = PlayerFixture::PLAYER_PRIVATE;
    private const string PRIVATE_NAME = 'Jane Smith';
    // On Jane's allow list (PrivateProfileViewerFixture)
    private const string FRIEND = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string STRANGER = PlayerFixture::PLAYER_REGULAR;

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideSurfaces(): iterable
    {
        yield 'Home' => ['/en/hub'];
        yield 'All page' => ['/en/hub/feed?chip=all'];
        yield 'Following page' => ['/en/hub/feed?chip=following'];
        yield 'Records page' => ['/en/hub/feed?chip=records'];
        yield 'Photos page' => ['/en/hub/feed?chip=photos'];
        yield 'Events page' => ['/en/hub/feed?chip=events'];
        yield 'Market page' => ['/en/hub/feed?chip=market'];
        yield 'Home on the Market chip' => ['/en/hub?chip=market'];
        // "↑ N new" put on top: every row written after the lowest id
        yield 'New items' => ['/en/hub/feed/new?chip=all&after={written-after-all}'];
        // An earlier day (complete since 2026-12-09), reached with a cursor 24 hours back
        yield 'Earlier day' => ['/en/hub/feed?chip=all&cursor={day-ago}'];
        // A group card's rows, loaded when it is opened (the rows' ids in the URL, read again through every condition);
        // a busy card's rows name nobody (its head does), so they prove nothing here
        yield 'Group rows (N more)' => ['/en/hub/feed/group?type=more&frame=feed-more-018d0000-0000-7000-8000-000000000001-rows&rows={all-rows}'];
        yield 'Group rows (puzzle)' => ['/en/hub/feed/group?type=puzzle_group&frame=feed-group-018d0000-0000-7000-8000-000000000001-rows&rows={all-rows}'];
    }

    protected function tearDown(): void
    {
        // The puzzle Q&A case switches its own flag (FEED_QA)
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    #[DataProvider('provideSurfaces')]
    public function testABlockedPlayerIsNowhere(string $url): void
    {
        // The finish cards' footers and the group rows' compact control (phase-3-reactions-share.md "Everywhere") are
        // part of every surface
        $browser = self::createClient();
        $url = $this->seedBlockedPlayerEverywhere($url);

        // Followed by the blocker too: a block still wins
        self::follow(self::BLOCKER, self::BLOCKED);
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = self::contentWithFrames($browser);
        self::assertTrue(
            str_contains($content, self::BLOCKED) || str_contains($content, self::BLOCKED_NAME),
            'The surface does not show the player to anyone - it is no canary.',
        );

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = self::contentWithFrames($browser);
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown the id of a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
    }

    public function testABlockGoesOneWayOnly(): void
    {
        // One row, one direction (docs/features/player-blocklist.md): the player who blocked never sees the blocked
        // one, while the blocked one still sees them
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        self::seedHomeFeed(self::getContainer(), [self::BLOCKED, self::BLOCKER]);
        /** @var string $blockerName */
        $blockerName = $database->fetchOne('SELECT name FROM player WHERE id = :id', ['id' => self::BLOCKER]);
        self::follow(self::BLOCKER, self::BLOCKED);
        self::follow(self::BLOCKED, self::BLOCKER);
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKED, 'blocked' => self::BLOCKER],
        );

        foreach (['/en/hub', '/en/hub/feed?chip=all', '/en/hub/feed?chip=following'] as $url) {
            TestingLogin::asPlayer($browser, self::BLOCKED);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = self::contentWithFrames($browser);
            self::assertStringNotContainsString('href="/en/player-profile/' . self::BLOCKER, $content, "{$url}: the blocker is shown a player they blocked.");
            self::assertStringNotContainsString($blockerName, $content, "{$url}: the blocker is shown a player they blocked.");

            TestingLogin::asPlayer($browser, self::BLOCKER);
            $browser->request('GET', $url);
            self::assertStringContainsString(self::BLOCKED_NAME, self::contentWithFrames($browser), "{$url}: a block hides the other way too.");
        }
    }

    /**
     * The blocked player's results made to show on every surface - a record with a public photo at a public event, one
     * of them a day back (the earlier-day page) - and followed by the bystander, so every surface has its positive
     * control. Returns the URL with its cursor filled in.
     */
    private function seedBlockedPlayerEverywhere(string $url): string
    {
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        self::seedHomeFeed($container, [self::BLOCKED]);
        self::follow(self::BYSTANDER, self::BLOCKED);

        $database->executeStatement(
            "UPDATE feed_event SET facts = facts || '{\"puzzle_record\": true, \"rank\": 1, \"of\": 40}'::jsonb, weight = 3, competition_id = :competition
            WHERE actor_id = :actor AND kind = 'finish'",
            ['actor' => self::BLOCKED, 'competition' => CompetitionFixture::COMPETITION_WJPC_2024],
        );

        /** @var list<string> $timeIds */
        $timeIds = $database->fetchFirstColumn(
            "SELECT solving_time_id FROM feed_event WHERE actor_id = :actor AND kind = 'finish' ORDER BY occurred_at DESC",
            ['actor' => self::BLOCKED],
        );
        self::assertNotEmpty($timeIds, 'No rows of the blocked player - no canary.');

        foreach ($timeIds as $timeId) {
            self::givePublicPhoto($database, $timeId);
        }

        if (str_contains($url, '{day-ago}') && count($timeIds) > 1) {
            $database->executeStatement(
                "UPDATE feed_event SET occurred_at = " . TestClock::SQL_NOW . " - INTERVAL '26 hours' WHERE solving_time_id = :id",
                ['id' => $timeIds[count($timeIds) - 1]],
            );
        }

        return strtr($url, [
            '{written-after-all}' => (new FeedCursor(TestClock::now()->modify('-1 hour'), '00000000-0000-7000-8000-000000000000'))->toString(),
            '{day-ago}' => (new FeedCursor(TestClock::now()->modify('-24 hours'), 'ffffffff-ffff-ffff-ffff-ffffffffffff'))->toString(),
            '{all-rows}' => str_contains($url, '{all-rows}') ? FeedRowIds::encode(self::feedEventIds($database)) : '',
        ]);
    }

    /**
     * The response with the rows of its group cards' frames (they load on open - HomeFeedGroupController): a player the
     * feed may not show must be in none of them, and a positive control may be in one
     */
    private static function contentWithFrames(KernelBrowser $browser): string
    {
        $content = (string) $browser->getResponse()->getContent();
        preg_match_all('~<turbo-frame [^>]*src="([^"]*/hub/feed/group\?[^"]*)"~', $content, $matches);

        foreach ($matches[1] as $src) {
            $browser->request('GET', html_entity_decode($src));
            self::assertResponseIsSuccessful();
            $content .= (string) $browser->getResponse()->getContent();
        }

        return $content;
    }

    /**
     * A group's rows (hub_feed_group) with every row of the log in them: a made-up list the frame must read through every
     * condition of the feed
     */
    private static function groupRowsOfTheWholeLog(): string
    {
        return '/en/hub/feed/group?type=more&frame=feed-more-018d0000-0000-7000-8000-000000000001-rows&rows='
            . FeedRowIds::encode(self::feedEventIds(self::getContainer()->get(Connection::class)));
    }

    /**
     * @return list<string>
     */
    private static function feedEventIds(Connection $database): array
    {
        /** @var list<string> $ids */
        $ids = $database->fetchFirstColumn('SELECT id FROM feed_event ORDER BY occurred_at DESC');

        return $ids;
    }

    private static function follow(string $follower, string $followed): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET favorite_players = CAST(CAST(favorite_players AS JSONB) || to_jsonb(CAST(:followed AS TEXT)) AS JSON) WHERE id = :follower',
            ['follower' => $follower, 'followed' => $followed],
        );
    }

    private static function givePublicPhoto(Connection $database, string $timeId): void
    {
        $database->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/feed-canary.jpg' WHERE id = :id", ['id' => $timeId]);
        $database->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT DO NOTHING', ['id' => $timeId]);
        $database->executeStatement(
            'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, created_at) VALUES (:photo, :id, :path, 0, ' . TestClock::SQL_NOW . ')',
            ['photo' => Uuid::uuid7()->toString(), 'id' => $timeId, 'path' => 'players/feed-canary.jpg'],
        );
    }

    public function testAPrivatePlayerIsNamedToHerFriendOnly(): void
    {
        // Applause and comments on: the footers and the group rows' compact control must not carry her either
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [self::PRIVATE]);

        TestingLogin::asPlayer($browser, self::FRIEND);
        $browser->request('GET', '/en/hub/feed?chip=all');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::PRIVATE_NAME, self::contentWithFrames($browser), 'Her friend does not see her - no canary.');
        self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::PRIVATE . '"', self::contentWithFrames($browser), 'Her name opens her card for her friend.');
        // A group's rows asked for directly, every row of the log in it
        $groupRows = self::groupRowsOfTheWholeLog();
        $browser->request('GET', $groupRows);
        self::assertStringContainsString(self::PRIVATE_NAME, (string) $browser->getResponse()->getContent(), 'Her friend does not see her in a group\'s rows - no canary.');
        self::assertStringContainsString('social-compact', (string) $browser->getResponse()->getContent(), 'The group\'s rows have no applause + comments control - no canary.');

        foreach ([self::STRANGER, self::BYSTANDER] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);

            foreach (['/en/hub', '/en/hub/feed?chip=all', '/en/hub/feed?chip=records', '/en/hub/feed?chip=photos', $groupRows] as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful();
                $content = self::contentWithFrames($browser);
                self::assertStringNotContainsString(self::PRIVATE_NAME, $content, "{$url}: a private player is named.");
                self::assertStringNotContainsString(self::PRIVATE, $content, "{$url}: a private player's id is in the page.");
            }
        }

        // Guests too
        $browser->getCookieJar()->clear();
        $browser->request('GET', '/en/hub');
        self::assertStringNotContainsString(self::PRIVATE, self::contentWithFrames($browser));
    }

    public function testATimeNeedingVerificationLeavesTheFeedAtOnce(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [self::BLOCKED]);
        TestingLogin::asPlayer($browser, self::BYSTANDER);

        $browser->request('GET', '/en/hub/feed?chip=all');
        self::assertStringContainsString(self::BLOCKED_NAME, self::contentWithFrames($browser));
        $groupRows = self::groupRowsOfTheWholeLog();
        $browser->request('GET', $groupRows);
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'A group\'s rows do not show her - no canary.');

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET suspicious = true WHERE player_id = :player',
            ['player' => self::BLOCKED],
        );

        foreach (['/en/hub/feed?chip=all', '/en/hub/feed?chip=records', '/en/hub/feed?chip=following', $groupRows] as $url) {
            $browser->request('GET', $url);
            $content = self::contentWithFrames($browser);
            // Her listings stay on Market; no finish of hers is left
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, "{$url}: a time needing verification is shown.");
        }
    }

    public function testAPuzzleHiddenByHandIsNotNamedBeforeItsMoment(): void
    {
        // Approved and in no round (the moderators' "Add puzzle", "Hidden until") - no competition's secret, hidden all the same
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        self::seedHomeFeed(self::getContainer(), [self::BLOCKED]);
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        /** @var list<string> $puzzleIds */
        $puzzleIds = $database->fetchFirstColumn(
            'SELECT id FROM puzzle WHERE id IN (SELECT puzzle_id FROM puzzle_solving_time WHERE player_id = :player) AND id NOT IN (SELECT puzzle_id FROM competition_round_puzzle)',
            ['player' => self::BLOCKED],
        );
        $surfaces = ['/en/hub/feed?chip=all', self::groupRowsOfTheWholeLog()];
        $shown = [];

        foreach ($surfaces as $url) {
            $browser->request('GET', $url);
            $content = self::contentWithFrames($browser);
            $shown[$url] = array_filter($puzzleIds, static fn (string $id): bool => str_contains($content, $id));
            self::assertNotSame([], $shown[$url], "{$url} links none of the puzzles - it is no canary.");
        }

        foreach ($puzzleIds as $puzzleId) {
            $database->executeStatement(
                'UPDATE puzzle SET approved = true, hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = :id",
                ['id' => $puzzleId],
            );
        }

        foreach ($shown as $url => $ids) {
            $browser->request('GET', $url);
            $content = self::contentWithFrames($browser);

            foreach ($ids as $puzzleId) {
                self::assertStringNotContainsString($puzzleId, $content, "{$url}: a puzzle hidden by hand is shown.");
            }
        }
    }

    public function testHiddenPlayersListLeavesOutABlockAndMasksAPrivatePlayer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "INSERT INTO feed_settings (player_id, updated_at, finishes_from, kinds, piece_buckets, hidden_player_ids, dismissed_beaten, seen_until_at, settings_version)
            VALUES (:viewer, " . TestClock::SQL_NOW . ", 'everyone', '{}', NULL, CAST(:hidden AS JSONB), '{}', NULL, 1)",
            ['viewer' => self::STRANGER, 'hidden' => json_encode([self::BLOCKED, self::PRIVATE, self::BYSTANDER])],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKED, 'blocked' => self::STRANGER],
        );

        TestingLogin::asPlayer($browser, self::STRANGER);
        $browser->request('GET', '/en/hub/feed/settings');
        self::assertResponseIsSuccessful();
        $content = self::contentWithFrames($browser);

        self::assertStringContainsString('Admin User', $content, 'The list shows nobody - no canary.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'A player blocked either way is listed.');
        self::assertStringNotContainsString(self::PRIVATE_NAME, $content, 'A private player is named.');
        self::assertStringNotContainsString(self::PRIVATE, $content, 'A private player\'s id is in the page.');
    }

    public function testAPrivateViewerSeesHerOwnCardsUnmasked(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [self::PRIVATE]);

        TestingLogin::asPlayer($browser, self::PRIVATE);
        $crawler = $browser->request('GET', '/en/hub/feed?chip=all');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::PRIVATE_NAME, self::contentWithFrames($browser), 'A private player is masked on her own cards.');
        self::assertCount(0, $crawler->filter('.hf-card-finish .hf-person .lb-avatar-private'));
    }

    public function testPhotosShowOnlyWhereTheResultShowsThemToOthers(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        self::seedHomeFeed(self::getContainer(), [self::BLOCKED]);

        /** @var string $timeId */
        $timeId = $database->fetchOne(
            "SELECT solving_time_id FROM feed_event WHERE actor_id = :actor AND kind = 'finish' ORDER BY occurred_at DESC LIMIT 1",
            ['actor' => self::BLOCKED],
        );
        $database->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/feed-canary.jpg' WHERE id = :id", ['id' => $timeId]);
        $database->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => $timeId]);
        $database->executeStatement(
            'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, created_at) VALUES (:photo, :id, :path, 0, ' . TestClock::SQL_NOW . ')',
            ['photo' => Uuid::uuid7()->toString(), 'id' => $timeId, 'path' => 'players/feed-canary.jpg'],
        );

        TestingLogin::asPlayer($browser, self::STRANGER);
        $crawler = $browser->request('GET', '/en/hub/feed?chip=photos');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('#feed-card-' . $this->feedEventOf($timeId) . ' img.hf-photo')->count(), 'A public photo is not shown - no canary.');

        // "Finish photos" off: no big photo in All
        $database->executeStatement(
            "INSERT INTO feed_settings (player_id, updated_at, finishes_from, kinds, piece_buckets, hidden_player_ids, dismissed_beaten, seen_until_at, settings_version)
            VALUES (:viewer, " . TestClock::SQL_NOW . ", 'everyone', '{\"photos\": false}', NULL, '[]', '{}', NULL, 1)",
            ['viewer' => self::STRANGER],
        );
        $crawler = $browser->request('GET', '/en/hub/feed?chip=all');
        self::assertCount(0, $crawler->filter('img.hf-photo'));

        // Switched to private: the photos go for everybody else, at once
        $database->executeStatement('UPDATE result_media SET photos_public = false WHERE puzzle_solving_time_id = :id', ['id' => $timeId]);
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $crawler = $browser->request('GET', '/en/hub/feed?chip=photos');
        self::assertCount(0, $crawler->filter('img.hf-photo'), 'A private photo is shown.');
    }

    private function feedEventOf(string $timeId): string
    {
        $id = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM feed_event WHERE solving_time_id = :id', ['id' => $timeId]);
        self::assertIsString($id);

        return $id;
    }

    public function testListingsAndRoundsKeepTheMarketplaceAndDraftRules(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $backfill = self::getContainer()->get(BackfillFeedEventsHandler::class);

        for ($day = 0; $day < 60; $day++) {
            $backfill(new BackfillFeedEvents(TestClock::now()->modify("-{$day} days")->format('Y-m-d')));
        }

        /** @var false|string $seller */
        $seller = $database->fetchOne("SELECT actor_id FROM feed_event WHERE kind = 'listing' GROUP BY actor_id ORDER BY COUNT(*) DESC LIMIT 1");
        self::assertIsString($seller, 'No listing rows - no canary.');
        $viewer = $seller === self::STRANGER ? self::BYSTANDER : self::STRANGER;
        $listings = static fn (string $html): int => substr_count($html, 'hf-card-listing');

        TestingLogin::asPlayer($browser, $viewer);
        $browser->request('GET', '/en/hub/feed?chip=market');
        $html = self::contentWithFrames($browser);
        $shown = $listings($html);
        self::assertGreaterThan(0, $shown, 'Market shows no listing - no canary.');

        // Reserved: off the feed - one of the seller's listings on this page (a bare LIMIT 1 could pick one that is not
        // shown anyway: its order follows the table's physical layout)
        preg_match_all('~class="hf-card[^"]*hf-card-listing[^"]*"\s+id="feed-card-([0-9a-f-]{36})"~', $html, $cardIds);
        $reserved = $database->fetchOne(
            "SELECT listing_id FROM feed_event WHERE kind = 'listing' AND actor_id = :seller AND id = ANY(CAST(:ids AS UUID[])) ORDER BY id LIMIT 1",
            ['seller' => $seller, 'ids' => '{' . implode(',', $cardIds[1]) . '}'],
        );
        self::assertIsString($reserved, 'None of the seller\'s listings is shown - no canary.');
        $database->executeStatement('UPDATE sell_swap_list_item SET reserved = true WHERE id = :id', ['id' => $reserved]);
        $browser->request('GET', '/en/hub/feed?chip=market');
        self::assertSame($shown - 1, $listings(self::contentWithFrames($browser)), 'A reserved listing is shown.');

        // A marketplace-banned seller and a seller private to the viewer: none of theirs
        $database->executeStatement('UPDATE player SET marketplace_banned = true WHERE id = :seller', ['seller' => $seller]);
        $browser->request('GET', '/en/hub/feed?chip=market');
        self::assertStringNotContainsString($seller, self::contentWithFrames($browser), 'A banned seller is promoted.');
        $database->executeStatement('UPDATE player SET marketplace_banned = false, is_private = true WHERE id = :seller', ['seller' => $seller]);
        $browser->request('GET', '/en/hub/feed?chip=market');
        self::assertStringNotContainsString($seller, self::contentWithFrames($browser), 'A private seller is shown.');

        // The seller never sees their own listings in the feed
        $database->executeStatement('UPDATE player SET is_private = false WHERE id = :seller', ['seller' => $seller]);
        TestingLogin::asPlayer($browser, $seller);
        $browser->request('GET', '/en/hub/feed?chip=market');
        $ownListing = $database->fetchOne("SELECT id FROM feed_event WHERE kind = 'listing' AND actor_id = :seller LIMIT 1", ['seller' => $seller]);
        self::assertIsString($ownListing);
        self::assertSame(0, substr_count(self::contentWithFrames($browser), 'feed-card-' . $ownListing), 'A seller is shown their own listing.');

        // A round of a draft event is never shown - while it is public, it is (positive control)
        $roundId = CompetitionRoundFixture::ROUND_CZECH_FINAL;
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $roundId]);
        $database->executeStatement(
            'UPDATE puzzle_solving_time SET competition_round_id = :round WHERE id = (SELECT id FROM puzzle_solving_time WHERE pieces_placed IS NULL AND suspicious = false ORDER BY id LIMIT 1)',
            ['round' => $roundId],
        );
        (self::getContainer()->get(RecordRoundResultsInFeedWhenPublished::class))(new OfficialRoundResultsPublished(Uuid::fromString($roundId)));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        /** @var false|array{id: string, competition_id: string} $round */
        $round = $database->fetchAssociative("SELECT id, competition_id FROM feed_event WHERE kind = 'round_results' AND competition_round_id = :round", ['round' => $roundId]);
        self::assertIsArray($round, 'No round rows - no canary.');

        TestingLogin::asPlayer($browser, $viewer);
        $browser->request('GET', '/en/hub/feed?chip=events');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('feed-card-' . $round['id'], self::contentWithFrames($browser), 'A public event\'s round is not shown - no canary.');

        $database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => $round['competition_id']]);
        $browser->request('GET', '/en/hub/feed?chip=events');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('feed-card-' . $round['id'], self::contentWithFrames($browser), 'A draft event\'s round is shown.');
    }

    public function testSomeoneFasterThanYouKeepsBlocksPrivacyMutesAndOvertakesOnly(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $viewer = self::STRANGER;
        /** @var string $puzzle */
        $puzzle = $database->fetchOne('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 1');

        // The viewer's solo time three days ago; then faster ones by the blocked and the private player
        self::insertFeedTime($container, $viewer, $puzzle, 5000, 60 * 24 * 3);
        $blockedTime = self::insertFeedTime($container, self::BLOCKED, $puzzle, 4000, 60);
        self::insertFeedTime($container, self::PRIVATE, $puzzle, 3900, 120);
        self::backfillHomeFeed($container);

        /** @var string $blockedEvent */
        $blockedEvent = $database->fetchOne('SELECT id FROM feed_event WHERE solving_time_id = :id', ['id' => $blockedTime]);

        TestingLogin::asPlayer($browser, $viewer);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $content = self::contentWithFrames($browser);
        self::assertStringContainsString('feed-beat-' . $blockedEvent, $content, 'No beat card - no canary.');
        self::assertStringContainsString(self::BLOCKED_NAME, $content);
        // Private to the viewer: no card naming her, no id
        self::assertStringNotContainsString(self::PRIVATE_NAME, $content, 'A private player is named on a beat card.');
        self::assertStringNotContainsString(self::PRIVATE, $content, 'A private player\'s id is on a beat card.');

        // Muted with "Hide %name% from my feed": no beat card either
        $database->executeStatement(
            "INSERT INTO feed_settings (player_id, updated_at, finishes_from, kinds, piece_buckets, hidden_player_ids, dismissed_beaten, seen_until_at, settings_version)
            VALUES (:viewer, " . TestClock::SQL_NOW . ", 'everyone', '[]', NULL, CAST(:hidden AS JSONB), '[]', NULL, 1)",
            ['viewer' => $viewer, 'hidden' => json_encode([self::BLOCKED])],
        );
        $browser->request('GET', '/en/hub');
        self::assertStringNotContainsString('feed-beat-' . $blockedEvent, self::contentWithFrames($browser), 'A muted player is on a beat card.');
        $database->executeStatement('DELETE FROM feed_settings WHERE player_id = :viewer', ['viewer' => $viewer]);

        // Blocked: nowhere
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $viewer, 'blocked' => self::BLOCKED],
        );
        $browser->request('GET', '/en/hub');
        $content = self::contentWithFrames($browser);
        self::assertStringNotContainsString(self::BLOCKED, $content, 'A blocked player\'s id is on a beat card.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'A blocked player is on a beat card.');
        $database->executeStatement('DELETE FROM user_block WHERE blocker_id = :viewer', ['viewer' => $viewer]);

        // Overtakes only: had the other player been faster than the viewer before, it is no news
        $database->executeStatement(
            "UPDATE feed_event SET facts = facts || '{\"prev_best_seconds\": 4500}'::jsonb WHERE id = :id",
            ['id' => $blockedEvent],
        );
        $browser->request('GET', '/en/hub');
        self::assertStringNotContainsString('feed-beat-' . $blockedEvent, self::contentWithFrames($browser), 'A player already faster before is a beat card.');
    }

    public function testAPrivateMemberOfSomebodyElsesPairIsMasked(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $tracker = self::BYSTANDER;
        // Not on her allow list and blocking nobody (the regular fixture player blocks her)
        $stranger = PlayerFixture::PLAYER_WITH_STRIPE;
        /** @var string $puzzle */
        $puzzle = $database->fetchOne('SELECT puzzle_id FROM puzzle_solving_time ORDER BY id LIMIT 1');

        $pairTime = self::insertFeedTime($container, $tracker, $puzzle, 2500, 20, [$tracker, self::PRIVATE]);
        self::backfillHomeFeed($container);
        /** @var string $pairEvent */
        $pairEvent = $database->fetchOne('SELECT id FROM feed_event WHERE solving_time_id = :id', ['id' => $pairTime]);
        // A record, so that the card is a card of its own in All for everybody
        $database->executeStatement("UPDATE feed_event SET facts = facts || '{\"puzzle_record\": true, \"rank\": 1, \"of\": 40}'::jsonb, weight = 3 WHERE id = :id", ['id' => $pairEvent]);
        self::follow($stranger, $tracker);
        self::follow(self::FRIEND, $tracker);

        TestingLogin::asPlayer($browser, self::FRIEND);
        $browser->request('GET', '/en/hub/feed?chip=following');
        $content = self::contentWithFrames($browser);
        self::assertStringContainsString('feed-card-' . $pairEvent, $content, 'The pair\'s card is not shown - no canary.');
        self::assertStringContainsString(self::PRIVATE_NAME, $content, 'Her friend does not see her name - no canary.');

        TestingLogin::asPlayer($browser, $stranger);

        foreach (['/en/hub', '/en/hub/feed?chip=all', '/en/hub/feed?chip=following', '/en/hub/feed?chip=records'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = self::contentWithFrames($browser);
            self::assertStringContainsString('feed-card-' . $pairEvent, $content, "{$url}: the pair's card is not shown - no canary.");
            self::assertStringNotContainsString(self::PRIVATE_NAME, $content, "{$url}: a private pair member is named.");
            self::assertStringNotContainsString(self::PRIVATE, $content, "{$url}: a private pair member's id is in the page.");
        }
    }

    /**
     * One puzzle finished again and again by the same pair names both (cards/_same_puzzle.html.twig): a private partner is
     * masked with no id, code or name, and a partner the viewer blocks takes the whole card away
     */
    public function testAPairsSessionOfOnePuzzleMasksAPrivatePartnerAndGoesWithABlock(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $tracker = self::BYSTANDER;
        $stranger = PlayerFixture::PLAYER_WITH_STRIPE;
        /** @var string $puzzle */
        $puzzle = $database->fetchOne('SELECT puzzle_id FROM puzzle_solving_time ORDER BY id LIMIT 1');

        foreach ([2500, 2600, 2700] as $index => $seconds) {
            self::insertFeedTime($container, $tracker, $puzzle, $seconds, 20 + 10 * $index, [$tracker, self::PRIVATE]);
        }

        self::backfillHomeFeed($container);

        TestingLogin::asPlayer($browser, self::FRIEND);
        $card = $browser->request('GET', '/en/hub')->filter('.hf-card-row.hf-card-busy');
        self::assertCount(1, $card, 'No session of one puzzle - no canary.');
        self::assertStringContainsString(self::PRIVATE_NAME, $card->html(), 'Her friend does not see her name - no canary.');

        TestingLogin::asPlayer($browser, $stranger);
        $card = $browser->request('GET', '/en/hub')->filter('.hf-card-row.hf-card-busy');
        self::assertCount(1, $card, 'The stranger does not see the card - no canary.');
        self::assertCount(2, $card->filter('.hf-person'));
        self::assertStringNotContainsString(self::PRIVATE_NAME, $card->outerHtml(), 'A private partner is named.');
        self::assertStringNotContainsString(self::PRIVATE, $card->outerHtml(), 'A private partner\'s id is in the card.');
        self::assertStringNotContainsStringIgnoringCase('player2', $card->outerHtml(), 'A private partner\'s code is in the card.');

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::FRIEND, 'blocked' => self::PRIVATE],
        );
        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertCount(0, $browser->request('GET', '/en/hub')->filter('.hf-card-row.hf-card-busy'), 'The blocker is shown a session with a player they blocked.');
    }

    /**
     * Phase 3 (docs/features/home-feed/phase-3-reactions-share.md "Read-side rules"): the reactions row on a pair's
     * card carries the time id only - never the private member's id, code or name, not even in its form fields
     */
    public function testTheReactionsRowOnAPairWithAPrivateMemberCarriesNoPlayerId(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $tracker = self::BYSTANDER;
        $stranger = PlayerFixture::PLAYER_WITH_STRIPE;
        /** @var string $puzzle */
        $puzzle = $database->fetchOne('SELECT puzzle_id FROM puzzle_solving_time ORDER BY id LIMIT 1');

        $pairTime = self::insertFeedTime($container, $tracker, $puzzle, 2500, 20, [$tracker, self::PRIVATE]);
        self::backfillHomeFeed($container);
        /** @var string $pairEvent */
        $pairEvent = $database->fetchOne('SELECT id FROM feed_event WHERE solving_time_id = :id', ['id' => $pairTime]);
        $database->executeStatement("UPDATE feed_event SET facts = facts || '{\"puzzle_record\": true, \"rank\": 1, \"of\": 40}'::jsonb, weight = 3 WHERE id = :id", ['id' => $pairEvent]);
        $database->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (gen_uuid_v7(), :time, :player, 'applause', " . TestClock::SQL_NOW . ')',
            ['time' => $pairTime, 'player' => self::FRIEND],
        );
        self::follow($stranger, $tracker);

        TestingLogin::asPlayer($browser, $stranger);
        $browser->request('GET', '/en/hub/feed?chip=following');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertStringContainsString('rx-' . $pairTime, $content, 'The pair\'s card has no reactions row - no canary.');
        self::assertStringNotContainsString(self::PRIVATE_NAME, $content, 'A private pair member is named.');
        self::assertStringNotContainsString(self::PRIVATE, $content, 'A private pair member\'s id is in the page.');
        self::assertStringNotContainsStringIgnoringCase('player2', $content, 'A private pair member\'s code is in the page.');
    }

    /**
     * Phase 4 (docs/features/home-feed/phase-4-comments.md "Read-side rules"): the 💬 entry on a pair's card carries the
     * time id and a count only - never the private member's or a private commenter's id, code or name; a comment by a
     * player the viewer blocks is not counted
     */
    public function testTheCommentEntryCarriesNoPlayerIdAndCountsWhatTheViewerIsShown(): void
    {
        // The entry is the post footer's (phase 3's "The post's footer"), which shows while reactions are visible
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $tracker = self::BYSTANDER;
        $stranger = PlayerFixture::PLAYER_WITH_STRIPE;
        /** @var string $puzzle */
        $puzzle = $database->fetchOne('SELECT puzzle_id FROM puzzle_solving_time ORDER BY id LIMIT 1');

        $pairTime = self::insertFeedTime($container, $tracker, $puzzle, 2500, 20, [$tracker, self::PRIVATE]);
        self::backfillHomeFeed($container);
        foreach ([self::PRIVATE, self::FRIEND, PlayerFixture::PLAYER_REGULAR] as $commenter) {
            $database->executeStatement(
                'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (gen_uuid_v7(), :time, :player, :content, ' . TestClock::SQL_NOW . ')',
                ['time' => $pairTime, 'player' => $commenter, 'content' => 'Comment by ' . $commenter],
            );
        }
        // The viewer blocks PLAYER_REGULAR: their comment is not counted for the viewer
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['blocker' => $stranger, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );
        self::follow($stranger, $tracker);

        TestingLogin::asPlayer($browser, $stranger);
        $browser->request('GET', '/en/hub/feed?chip=following');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertStringContainsString('rc-entry-n-' . $pairTime . '">2<', $content, 'The pair\'s card has no comment entry counting what the viewer is shown - no canary.');
        self::assertStringNotContainsString(self::PRIVATE_NAME, $content, 'A private pair member or commenter is named.');
        self::assertStringNotContainsString(self::PRIVATE, $content, 'A private player\'s id is in the page.');
        self::assertStringNotContainsStringIgnoringCase('player2', $content, 'A private player\'s code is in the page.');
    }

    /**
     * The question card (docs/features/home-feed/phase-5-puzzle-qa.md "The feed card", GetQuestionsForYou): a private
     * asker's question reaches the routed solver on Home and the Following chip with the asker masked - no id, no code,
     * no name - never on a content chip; a block either way and a feed mute of the asker take the card away.
     */
    public function testTheQuestionCardMasksAPrivateAskerAndKeepsBlocksAndMutes(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        // A stranger to Jane (not on her allow list) who solved PUZZLE_1000_02
        $receiver = PlayerFixture::PLAYER_WITH_STRIPE;
        $question = self::asString($database->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at, routed_at) VALUES (gen_uuid_v7(), 'question', :puzzle, :asker, 'en', 'Card canary question?', " . TestClock::SQL_NOW . " - INTERVAL '1 hour', " . TestClock::SQL_NOW . " - INTERVAL '1 hour') RETURNING id::text",
            ['puzzle' => PuzzleFixture::PUZZLE_1000_02, 'asker' => self::PRIVATE],
        ));
        $database->executeStatement(
            'INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave) VALUES (:q, :p, ' . TestClock::SQL_NOW . " - INTERVAL '1 hour', 1)",
            ['q' => $question, 'p' => $receiver],
        );
        $card = '#feed-question-' . $question;
        // The Following chip of a player who follows nobody is its empty state - the receiver follows the bystander
        self::follow($receiver, self::BYSTANDER);
        TestingLogin::asPlayer($browser, $receiver);

        foreach (['/en/hub', '/en/hub/feed?chip=following'] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter($card), "{$url}: the routed solver gets the card (else the rest proves nothing).");
            self::assertStringContainsString('Card canary question?', $crawler->filter($card)->text());
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString(self::PRIVATE_NAME, $content, "{$url}: a private asker is named.");
            self::assertStringNotContainsString(self::PRIVATE, $content, "{$url}: a private asker's id is in the page.");
            self::assertStringNotContainsStringIgnoringCase('player2', $content, "{$url}: a private asker's code is in the page.");
        }

        $crawler = $browser->request('GET', '/en/hub/feed?chip=records');
        self::assertCount(0, $crawler->filter($card), 'a content chip stays pure (D-card-chips)');

        $block = static function (string $blocker, string $blocked) use ($database): string {
            $id = Uuid::uuid7()->toString();
            $database->executeStatement(
                "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
                ['id' => $id, 'blocker' => $blocker, 'blocked' => $blocked],
            );

            return $id;
        };

        foreach (['the receiver blocks the asker' => [$receiver, self::PRIVATE], 'the asker blocks the receiver' => [self::PRIVATE, $receiver]] as $case => [$blocker, $blocked]) {
            $blockId = $block($blocker, $blocked);

            foreach (['/en/hub', '/en/hub/feed?chip=following'] as $url) {
                $crawler = $browser->request('GET', $url);
                self::assertCount(0, $crawler->filter($card), "{$url}: {$case} - the card is gone.");
            }

            $database->executeStatement('DELETE FROM user_block WHERE id = :id', ['id' => $blockId]);
        }

        $database->executeStatement(
            "INSERT INTO feed_settings (player_id, updated_at, kinds, hidden_player_ids, dismissed_beaten)
            VALUES (:player, " . TestClock::SQL_NOW . ", '{}'::jsonb, CAST(:hidden AS jsonb), '[]'::jsonb)
            ON CONFLICT (player_id) DO UPDATE SET hidden_player_ids = EXCLUDED.hidden_player_ids",
            ['player' => $receiver, 'hidden' => json_encode([self::PRIVATE])],
        );

        foreach (['/en/hub', '/en/hub/feed?chip=following'] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertCount(0, $crawler->filter($card), "{$url}: a feed mute of the asker takes the card away.");
        }
    }

    private static function asString(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
