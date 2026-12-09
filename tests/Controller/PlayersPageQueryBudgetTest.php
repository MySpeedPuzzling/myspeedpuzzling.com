<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Message\RecalculateCommunityStats;
use SpeedPuzzling\Web\MessageHandler\RecalculateCommunityStatsHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

/**
 * The Players pages read precomputed tables, one statement per section (docs/features/players-page/README.md,
 * "Performance budgets"). A guest's page is the whole cost; a signed-in page adds what every signed-in request loads
 * (profile, unread counts) plus Suggested for you.
 */
final class PlayersPageQueryBudgetTest extends WebTestCase
{
    use QueryCountAssertions;

    #[DataProvider('provideGuestBudgets')]
    public function testGuestPageCost(string $url, int $budget): void
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);

        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, $budget, $url);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideGuestBudgets(): iterable
    {
        // countries (scope picker + tiles + Cup share it), facts (scope + world), upcoming events, Most active (4 periods
        // and the moments), People (docs/features/home-feed/phase-1-community.md "Statement budget")
        yield 'community page, world' => ['/en/puzzlers', 5];
        yield 'community page, a country' => ['/en/puzzlers?scope=cz', 5];
        yield 'community page, another period' => ['/en/puzzlers?period=week', 5];
        // the cards, the countries of the "Where" select
        yield 'directory' => ['/en/puzzlers/all', 2];
        yield 'directory, Most active of a week, solo' => ['/en/puzzlers/all?period=week&kind=solo', 2];
        // public players exist (robots), facts, upcoming events, Most active, People, the cards
        yield 'country page' => ['/en/players-from-country/cz', 6];
        // the profile, the card's numbers
        yield 'player card' => ['/en/puzzler-card/' . PlayerFixture::PLAYER_ADMIN, 2];
    }

    /**
     * The person lists from the shared cache (CommunityPeopleLists): each is one statement by primary key, the read-time
     * guard - the two lists' own statements (every counted player joined with the player table) do not run.
     */
    #[DataProvider('provideCachedListPages')]
    public function testCachedPersonListsCostOneGuardStatementEach(string $url, int $budget): void
    {
        $browser = self::createClient();
        // One kernel (services reset between requests, like a FrankenPHP worker) and a pool on disk of this test alone:
        // the in-memory test pool is emptied by every reset, Redis in production is not
        $browser->disableReboot();
        $pool = new FilesystemAdapter('community_people_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/community-people-budget');
        self::getContainer()->set('community_people_cache', $pool);
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        try {
            $browser->request('GET', $url);
            $this->startCountingQueries($browser);
            $browser->request('GET', $url);

            self::assertResponseIsSuccessful();
            $this->assertQueryCountAtMost($browser, $budget, $url);

            foreach ($this->executedSql($browser) as $sql) {
                self::assertStringNotContainsString('WITH people AS MATERIALIZED', $sql, 'A cached person list ran its own statement.');
            }
        } finally {
            $pool->clear();
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideCachedListPages(): iterable
    {
        yield 'community page, world' => ['/en/puzzlers', 5];
        yield 'community page, a country' => ['/en/puzzlers?scope=cz', 5];
        yield 'country page' => ['/en/players-from-country/cz', 6];
    }

    public function testSignedInPageCost(): void
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/puzzlers');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/puzzlers');

        self::assertResponseIsSuccessful();
        // the guest's 5 + suggestions + what every signed-in request loads (the viewer's country for the picker rides on
        // the profile)
        $this->assertQueryCountAtMost($browser, 10, 'players page, signed in');
    }

    public function testTheAppsScopeSheetCostsOneStatement(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; build/1300; Hotwire Native iOS; bridge-components: [search top-bar]']);
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $browser->request('GET', '/native/en/community/scope');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/native/en/community/scope');

        self::assertResponseIsSuccessful();
        // the countries
        $this->assertQueryCountAtMost($browser, 1, 'scope sheet');
    }
}
