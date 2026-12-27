<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Component\RecentActivity;
use SpeedPuzzling\Web\Query\GetRanking;
use SpeedPuzzling\Web\Query\GetRecentActivity;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Sentry WEB-BP: the feed ranked the signed-in player against everybody on every
 * puzzle they ever solved just to print "My time", and loaded its items twice.
 */
final class RecentActivityTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use QueryCountAssertions;

    private const int LIMIT = 20;

    public function testMyTimeLinesStayTheSameWithoutTheFullRanking(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // Warm-up, so one-off work of a player's first request (locale sync) is not counted
        $this->createLiveComponent(RecentActivity::class, ['limit' => self::LIMIT], $browser)->setRouteLocale('en')->render();

        $component = $this->createLiveComponent(RecentActivity::class, ['limit' => self::LIMIT, 'showLimit' => 4], $browser);
        $component->setRouteLocale('en');

        $this->startCountingQueries($browser);
        $html = $component->render()->toString();

        // On a computer it stands under the time, on a phone among the facts: one of the two is shown
        preg_match_all('~<small class="result-row-wide">My time: <span class="tabular-nums">(.+?)</span>~', $html, $matches);
        self::assertSame(count($matches[1]), substr_count($html, 'result-row-phone result-row-mine'));
        self::assertNotEmpty($matches[1], 'Fixtures must show at least one "My time" line');
        self::assertSame($this->expectedMyTimes($browser->getContainer()), $matches[1]);

        $sql = $this->executedSql($browser);
        self::assertCount(1, array_filter($sql, static fn (string $query): bool => str_contains($query, 'ORDER BY puzzle_solving_time.tracked_at DESC')), 'The items are loaded once');
        self::assertCount(0, array_filter($sql, static fn (string $query): bool => str_contains($query, 'RANK() OVER')), 'No full ranking for "My time"');
        // profile + user account + items + best times + the footers' applause counts and comment summaries (one
        // statement each for the list - ListSocialQueryBudgetTest)
        $this->assertQueryCountAtMost($browser, 6, 'recent activity, signed in');
    }

    public function testEveryCellStandsUnderTheNameOfItsColumn(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $columns = ['Picture', 'Who', 'Puzzle', 'Details', 'Applause and comments', 'When', 'Time', 'Actions'];

        // On a player's own profile the puzzle leads
        foreach (
            [
            [['limit' => self::LIMIT], $columns],
            [['limit' => self::LIMIT, 'playerId' => PlayerFixture::PLAYER_REGULAR, 'isOnProfile' => true], array_values(array_diff($columns, ['Who']))],
            ] as [$props, $expected]
        ) {
            $table = $this->feed($browser, $props)->filter('table.result-table');

            self::assertSame($expected, $table->filter('thead th[scope="col"]')->each(static fn (Crawler $name): string => $name->text()));
            self::assertSame([count($expected)], array_values(array_unique($table->filter('tbody tr.result-row')->each(static fn (Crawler $row): int => $row->filter('td')->count()))));
        }
    }

    public function testTheViewersOwnResultsAreMarkedAmongOtherPeoplesOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $rows = $this->feed($browser, ['limit' => 100])->filter('tr.result-row');
        $own = $rows->filter('.result-row-you');
        self::assertGreaterThan(0, $own->count());
        self::assertLessThan($rows->count(), $own->count());
        self::assertSame(['You'], array_values(array_unique($own->each(static fn (Crawler $row): string => $row->filter('.result-row-you-pill')->text()))));
        self::assertCount($own->count(), $rows->filter('.result-row-you-pill'));

        $profile = $this->feed($browser, ['limit' => 100, 'playerId' => PlayerFixture::PLAYER_REGULAR, 'isOnProfile' => true]);
        self::assertGreaterThan(0, $profile->filter('tr.result-row')->count());
        self::assertCount(0, $profile->filter('.result-row-you, .result-row-you-pill, .result-row-mine'));
    }

    public function testATeamWithANameShowsItAndNobodysPhotoIsShown(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/somebody/private.jpg'");
        $teamId = $connection->fetchOne('SELECT puzzling_team_id FROM puzzle_solving_time JOIN player ON player.id = player_id WHERE puzzling_team_id IS NOT NULL AND suspicious = false AND is_private = false ORDER BY tracked_at DESC LIMIT 1');
        self::assertIsString($teamId);
        $connection->executeStatement('UPDATE puzzling_team SET name = NULL');
        $connection->executeStatement("UPDATE puzzling_team SET name = 'The Corner Hunters' WHERE id = :id", ['id' => $teamId]);

        $feed = $this->feed($browser, ['limit' => 100]);

        $teams = array_unique($feed->filter('.result-row a.result-pill')->each(static fn (Crawler $pill): string => $pill->text()));
        self::assertSame(['The Corner Hunters'], array_values($teams), 'A pair or team without a name needs no pill: its people are listed');
        self::assertStringContainsString($teamId, (string) $feed->filter('.result-row a.result-pill')->attr('href'));
        self::assertStringNotContainsString('private.jpg', $feed->html());
        self::assertCount(0, $feed->filter('.result-row-photos'));
    }

    /**
     * @param array<string, mixed> $props
     */
    private function feed(KernelBrowser $browser, array $props): Crawler
    {
        $component = $this->createLiveComponent(RecentActivity::class, $props, $browser);
        $component->setRouteLocale('en');

        return $component->render()->crawler();
    }

    /**
     * The "My time" lines the component rendered with GetRanking::allForPlayer().
     *
     * @return list<string>
     */
    private function expectedMyTimes(ContainerInterface $container): array
    {
        /** @var GetRecentActivity $getRecentActivity */
        $getRecentActivity = $container->get(GetRecentActivity::class);
        /** @var GetRanking $getRanking */
        $getRanking = $container->get(GetRanking::class);
        /** @var PuzzlingTimeFormatter $formatter */
        $formatter = $container->get(PuzzlingTimeFormatter::class);

        $ranking = $getRanking->allForPlayer(PlayerFixture::PLAYER_REGULAR);
        $expected = [];

        foreach ($getRecentActivity->latest(self::LIMIT) as $item) {
            if ($item->playerId !== PlayerFixture::PLAYER_REGULAR && $item->players === null && isset($ranking[$item->puzzleId])) {
                $expected[] = $formatter->formatTime($ranking[$item->puzzleId]->time);
            }
        }

        return $expected;
    }

    /**
     * @return list<string>
     */
    private function executedSql(KernelBrowser $browser): array
    {
        $profile = $browser->getProfile();
        self::assertInstanceOf(Profile::class, $profile);

        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        /** @var array<string, list<array{sql: string}>> $queriesByConnection */
        $queriesByConnection = $collector->getQueries();
        $sql = [];

        foreach ($queriesByConnection as $queries) {
            foreach ($queries as $query) {
                $sql[] = $query['sql'];
            }
        }

        return $sql;
    }
}
