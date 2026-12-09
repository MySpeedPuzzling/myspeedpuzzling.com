<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\SnapshotFeedStats;
use SpeedPuzzling\Web\MessageHandler\SnapshotFeedStatsHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryFeedStatsCounter;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * feed_daily_stats (docs/features/home-feed/ranking.md "How we'll know"): the feed's requests count pages by number,
 * cards by kind, chip views, visits and "↑ N new" taps per platform - counts only, no player id - and the daily copy
 * stores them, idempotently
 */
final class HomeFeedStatsTest extends WebTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->overrideFeatureFlagEnv('HOME_FEED', true);
        InMemoryFeedStatsCounter::clear();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        InMemoryFeedStatsCounter::clear();

        parent::tearDown();
    }

    public function testTheFeedCountsWhatIsReadAndTheCopyStoresIt(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $next = $crawler->filter('.hf-next');
        self::assertCount(1, $next);
        self::assertStringContainsString('page=2', (string) $next->attr('data-url'));
        $browser->request('GET', (string) $next->attr('data-url'));
        $browser->request('GET', '/en/hub/feed?chip=photos');
        $browser->request('GET', '/en/hub/feed/new?chip=all&after=' . rtrim(strtr(base64_encode('2026-10-14 11:00:00.000000|018d0000-0000-0000-0000-0000000000aa'), '+/', '-_'), '='));

        $handler = self::getContainer()->get(SnapshotFeedStatsHandler::class);
        self::assertGreaterThan(0, $handler(new SnapshotFeedStats(1)));
        // Run twice: the same numbers
        $handler(new SnapshotFeedStats(1));

        $database = self::getContainer()->get(Connection::class);
        /** @var array<string, int|string> $counts */
        $counts = $database->fetchAllKeyValue("SELECT platform || '|' || chip || '|' || metric, count FROM feed_daily_stats");

        self::assertSame(1, (int) ($counts['web|all|page_1'] ?? 0));
        self::assertSame(1, (int) ($counts['web|all|page_2'] ?? 0));
        self::assertSame(1, (int) ($counts['web|photos|chip_view'] ?? 0));
        self::assertSame(1, (int) ($counts['web|all|new_pill_tap'] ?? 0));
        self::assertSame(1, array_sum(array_map('intval', array_intersect_key($counts, array_flip(['web|all|visit_first', 'web|all|visit_back_1h', 'web|all|visit_back_1d', 'web|all|visit_back_7d', 'web|all|visit_back_later'])))));
        self::assertGreaterThan(0, (int) ($counts['web|all|card_more'] ?? 0) + (int) ($counts['web|all|card_finish'] ?? 0));

        // Aggregate only: the table has no column that could hold who
        /** @var list<string> $columns */
        $columns = $database->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_name = 'feed_daily_stats' ORDER BY column_name");
        self::assertSame(['chip', 'count', 'day', 'id', 'metric', 'platform'], $columns);
    }
}
