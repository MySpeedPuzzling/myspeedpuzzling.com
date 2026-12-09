<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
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
}
