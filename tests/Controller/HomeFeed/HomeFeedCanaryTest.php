<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use SpeedPuzzling\Web\MessageHandler\BackfillFeedEventsHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The read-side rules on every surface of Home's feed (docs/features/home-feed/phase-2-feed.md "Read-side rules and
 * canary tests"; the BlocklistCanaryTest / PrivateProfileCanaryTest pattern for pages that need the flag and a log):
 * - a blocked player is nowhere for the blocker - Home, every chip's page, the new-items fragment - while a bystander
 *   sees them (else the page proves nothing);
 * - a private player is named only to the player on her allow list; for anybody else neither her name nor her id is
 *   anywhere in the HTML (memory: masked rows carry no player id);
 * - a time marked as needing verification is gone from the feed at once (read-time filter);
 * - Customize feed → Hidden players leaves out a player blocked either way and masks one who became private.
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

    protected function setUp(): void
    {
        parent::setUp();
        $this->overrideFeatureFlagEnv('HOME_FEED', true);
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideSurfaces(): iterable
    {
        yield 'Home' => ['/en/hub'];
        yield 'All page' => ['/en/hub/feed?chip=all'];
        yield 'Following page' => ['/en/hub/feed?chip=following'];
        yield 'Market page' => ['/en/hub/feed?chip=market'];
        yield 'Home on the Market chip' => ['/en/hub?chip=market'];
    }

    #[DataProvider('provideSurfaces')]
    public function testABlockedPlayerIsNowhere(string $url): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [self::BLOCKED]);

        // Followed by the blocker too: a block still wins
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        if (str_contains($url, 'following') === false) {
            self::assertTrue(
                str_contains($content, self::BLOCKED) || str_contains($content, self::BLOCKED_NAME),
                'The surface does not show the player to anyone - it is no canary.',
            );
        }

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown the id of a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
    }

    public function testAPrivatePlayerIsNamedToHerFriendOnly(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [self::PRIVATE]);

        TestingLogin::asPlayer($browser, self::FRIEND);
        $browser->request('GET', '/en/hub/feed?chip=all');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::PRIVATE_NAME, (string) $browser->getResponse()->getContent(), 'Her friend does not see her - no canary.');

        foreach ([self::STRANGER, self::BYSTANDER] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);

            foreach (['/en/hub', '/en/hub/feed?chip=all', '/en/hub/feed?chip=records', '/en/hub/feed?chip=photos'] as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful();
                $content = (string) $browser->getResponse()->getContent();
                self::assertStringNotContainsString(self::PRIVATE_NAME, $content, "{$url}: a private player is named.");
                self::assertStringNotContainsString(self::PRIVATE, $content, "{$url}: a private player's id is in the page.");
            }
        }

        // Guests too
        $browser->getCookieJar()->clear();
        $browser->request('GET', '/en/hub');
        self::assertStringNotContainsString(self::PRIVATE, (string) $browser->getResponse()->getContent());
    }

    public function testATimeNeedingVerificationLeavesTheFeedAtOnce(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [self::BLOCKED]);
        TestingLogin::asPlayer($browser, self::BYSTANDER);

        $browser->request('GET', '/en/hub/feed?chip=all');
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent());

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET suspicious = true WHERE player_id = :player',
            ['player' => self::BLOCKED],
        );

        foreach (['/en/hub/feed?chip=all', '/en/hub/feed?chip=records', '/en/hub/feed?chip=following'] as $url) {
            $browser->request('GET', $url);
            $content = (string) $browser->getResponse()->getContent();
            // Her listings stay on Market; no finish of hers is left
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, "{$url}: a time needing verification is shown.");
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
        $content = (string) $browser->getResponse()->getContent();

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
        self::assertStringContainsString(self::PRIVATE_NAME, (string) $browser->getResponse()->getContent(), 'A private player is masked on her own cards.');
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
        $shown = $listings((string) $browser->getResponse()->getContent());
        self::assertGreaterThan(0, $shown, 'Market shows no listing - no canary.');

        // Reserved: off the feed
        $database->executeStatement(
            "UPDATE sell_swap_list_item SET reserved = true WHERE id = (SELECT listing_id FROM feed_event WHERE kind = 'listing' AND actor_id = :seller LIMIT 1)",
            ['seller' => $seller],
        );
        $browser->request('GET', '/en/hub/feed?chip=market');
        self::assertSame($shown - 1, $listings((string) $browser->getResponse()->getContent()), 'A reserved listing is shown.');

        // A marketplace-banned seller and a seller private to the viewer: none of theirs
        $database->executeStatement('UPDATE player SET marketplace_banned = true WHERE id = :seller', ['seller' => $seller]);
        $browser->request('GET', '/en/hub/feed?chip=market');
        self::assertStringNotContainsString($seller, (string) $browser->getResponse()->getContent(), 'A banned seller is promoted.');
        $database->executeStatement('UPDATE player SET marketplace_banned = false, is_private = true WHERE id = :seller', ['seller' => $seller]);
        $browser->request('GET', '/en/hub/feed?chip=market');
        self::assertStringNotContainsString($seller, (string) $browser->getResponse()->getContent(), 'A private seller is shown.');

        // The seller never sees their own listings in the feed
        $database->executeStatement('UPDATE player SET is_private = false WHERE id = :seller', ['seller' => $seller]);
        TestingLogin::asPlayer($browser, $seller);
        $browser->request('GET', '/en/hub/feed?chip=market');
        $ownListing = $database->fetchOne("SELECT id FROM feed_event WHERE kind = 'listing' AND actor_id = :seller LIMIT 1", ['seller' => $seller]);
        self::assertIsString($ownListing);
        self::assertSame(0, substr_count((string) $browser->getResponse()->getContent(), 'feed-card-' . $ownListing), 'A seller is shown their own listing.');

        // A round of a draft event is never shown
        /** @var false|array{round_name: string, competition_id: string} $round */
        $round = $database->fetchAssociative(
            "SELECT cr.name AS round_name, fe.competition_id FROM feed_event fe JOIN competition_round cr ON cr.id = fe.competition_round_id WHERE fe.kind = 'round_results' LIMIT 1",
        );

        if ($round !== false) {
            TestingLogin::asPlayer($browser, $viewer);
            $database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => $round['competition_id']]);
            $browser->request('GET', '/en/hub/feed?chip=events');
            self::assertResponseIsSuccessful();
            $roundEvent = $database->fetchOne("SELECT id FROM feed_event WHERE kind = 'round_results' AND competition_id = :id LIMIT 1", ['id' => $round['competition_id']]);
            self::assertIsString($roundEvent);
            self::assertStringNotContainsString('feed-card-' . $roundEvent, (string) $browser->getResponse()->getContent(), 'A draft event\'s round is shown.');
        }
    }
}
