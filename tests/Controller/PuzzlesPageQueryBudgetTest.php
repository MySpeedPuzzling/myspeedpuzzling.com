<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\PopularPuzzlesSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The puzzle database's starting view (docs/features/puzzle-overview/popular-puzzles.md "Caching and performance"):
 * warm, every window is read from the shared cache - the page costs what it cost before plus the read-time guard (one
 * statement over the cached puzzle ids, one over the cached events). Nothing ranks or aggregates per request.
 */
final class PuzzlesPageQueryBudgetTest extends WebTestCase
{
    use PopularPuzzlesSeeding;
    use QueryCountAssertions;

    protected function tearDown(): void
    {
        self::clearPopularCache();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideWindows(): iterable
    {
        // The read-time guard: the cached puzzle ids, the cached events and tags - one guard over the week (Trending skips
        // its first rows in every window), the picked window and the strips together
        yield 'this week' => ['/en/puzzle', 2];
        yield 'this month' => ['/en/puzzle?period=month', 2];
        // The most-solved list itself is cached (initial_puzzles_v7) - guarded with the week and the strips
        yield 'all time' => ['/en/puzzle?period=all-time', 2];
    }

    #[DataProvider('provideWindows')]
    public function testAGuestsWarmPageCost(string $url, int $budget): void
    {
        $browser = self::createClient();
        $this->seed();

        $browser->request('GET', $url); // warm the shared entries
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);

        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, $budget, $url);
        $this->assertNothingRankedPerRequest($this->executedSql($browser));
    }

    /**
     * The guest's statements + what every signed-in request loads (account, profile, unread messages + notifications,
     * the Puzzled 2026 menu row's solve check since 2026-12-11)
     * + the viewer's statuses and best times on the shown rows
     */
    #[DataProvider('provideWindows')]
    public function testASignedInWarmPageCost(string $url, int $guestBudget): void
    {
        $browser = self::createClient();
        $this->seed();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);

        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, $guestBudget + 7, $url);
        $this->assertNothingRankedPerRequest($this->executedSql($browser));
    }

    private function seed(): void
    {
        self::quietFixtures();
        self::clearPopularCache();
        self::seedPopularWeek();
        self::getContainer()->get(PopularPuzzles::class)->refresh();
    }

    /**
     * @param list<string> $statements
     */
    private function assertNothingRankedPerRequest(array $statements): void
    {
        foreach ($statements as $sql) {
            self::assertDoesNotMatchRegularExpression('/COUNT\(DISTINCT\s+\w+\.player_id/i', $sql, 'A warm page ranks nothing per request: ' . $sql);
        }
    }
}
