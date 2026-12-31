<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\MarkSolvingTimeSuspiciousDirectly;
use SpeedPuzzling\Web\Query\GetResultEventName;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\PopularChipKind;
use SpeedPuzzling\Web\Value\PopularEventKind;
use SpeedPuzzling\Web\Value\PopularWindow;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A series pick (docs/features/events-page/high-frequency-series.md) is a normal result of its series - and the read
 * side has no chokepoint: every reader joins the event by hand (SeriesPickQueryCoverageTest guards the files). This
 * test proves the surfaces: a **series-level** time (the player picked the series, no edition identified) shows the
 * series' badge linking the series page, an **automatic** time (the edition MySpeedPuzzling found) shows "series ·
 * edition" linking the edition page - exactly like an edition the player picked. **Add every new surface showing a
 * time's event here.**
 *
 * John Doe saved the series-level time, Michael Johnson the automatic one - each the fastest 500-piece solo time.
 */
final class SeriesPickCanaryTest extends WebTestCase
{
    use TimesBoardSnapshotSwitch;
    use LeaderboardSeeding;
    use PopularPuzzlesSeeding;

    private const string SERIES_LEVEL_PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string SERIES_LEVEL_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string AUTOMATIC_PLAYER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string AUTOMATIC_USER = PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID;
    private const string SERIES_LABEL = 'Lantern Weekly Jam';
    private const string EDITION_LABEL = 'Lantern Weekly Jam · Jam No. 154';

    private KernelBrowser $browser;
    private SeriesEditionScenario $scenario;
    private string $seriesLevelPuzzleId;
    private string $automaticPuzzleId;
    private string $seriesLevelTimeId;
    private string $automaticTimeId;
    private string $seriesUrl;
    private string $editionUrl;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->scenario = new SeriesEditionScenario(self::getContainer());

        $seriesId = $this->scenario->series();
        $this->seriesLevelPuzzleId = $this->scenario->puzzle('Copper Lighthouse');
        $this->automaticPuzzleId = $this->scenario->puzzle('Starry Harbor');
        $editionId = $this->scenario->edition($seriesId, 'Jam No. 154', '2026-10-07');
        $this->scenario->round($editionId, RoundCategory::Solo, '2026-10-07 19:00', puzzleIds: [$this->automaticPuzzleId]);

        // Far from the only edition: not identified, a series-level time
        $this->seriesLevelTimeId = $this->add(self::SERIES_LEVEL_USER, $this->seriesLevelPuzzleId, '2026-09-01 20:00:00', $seriesId);
        // The jam's puzzle on its day: matched by the puzzle
        $this->automaticTimeId = $this->add(self::AUTOMATIC_USER, $this->automaticPuzzleId, '2026-10-07 20:00:00', $seriesId);

        self::assertNull($this->scenario->link($this->seriesLevelTimeId)['competition_id']);
        self::assertSame($editionId, $this->scenario->link($this->automaticTimeId)['competition_id']);

        /** @var array{series_slug: string, edition_slug: string} $slugs */
        $slugs = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT cs.slug AS series_slug, c.slug AS edition_slug FROM competition c INNER JOIN competition_series cs ON cs.id = c.series_id WHERE c.id = :id',
            ['id' => $editionId],
        );
        $this->seriesUrl = '/en/series/' . $slugs['series_slug'];
        $this->editionUrl = $this->seriesUrl . '/' . $slugs['edition_slug'];
    }

    public function testProfileResults(): void
    {
        $this->assertSeriesBadge($this->page('/en/player-results/' . self::SERIES_LEVEL_PLAYER));
        $this->assertEditionBadge($this->page('/en/player-results/' . self::AUTOMATIC_PLAYER));
    }

    /**
     * The picture of a result leaves the site (docs/features/result-picture.md): an edition is named with its series, a time
     * without an edition by the series alone - and nothing at all while the series is not public
     */
    public function testThePictureOfAResultNamesTheSeriesWhileItIsPublic(): void
    {
        $names = self::getContainer()->get(GetResultEventName::class);
        $connection = self::getContainer()->get(Connection::class);
        $seriesId = $this->scenario->link($this->automaticTimeId)['competition_series_id'];
        $series = $connection->fetchOne('SELECT name FROM competition_series WHERE id = :id', ['id' => $seriesId]);
        self::assertIsString($series);

        self::assertSame($series . ' – Jam No. 154', $names->byTimeId($this->automaticTimeId)['event']);
        self::assertSame(['event' => $series, 'round' => null, 'roundGeneratedName' => null], $names->byTimeId($this->seriesLevelTimeId));

        foreach (['is_draft = true', 'is_draft = false, approved_at = NULL', "approved_at = '2026-01-01', rejected_at = '2026-01-02'"] as $hidden) {
            $connection->executeStatement("UPDATE competition_series SET {$hidden} WHERE id = :id", ['id' => $seriesId]);

            foreach ([$this->automaticTimeId, $this->seriesLevelTimeId] as $timeId) {
                self::assertSame(['event' => null, 'round' => null, 'roundGeneratedName' => null], $names->byTimeId($timeId), $hidden);
            }
        }
    }

    public function testPuzzleLeaderboard(): void
    {
        $this->assertSeriesBadge($this->page('/en/puzzle/' . $this->seriesLevelPuzzleId));
        $this->assertEditionBadge($this->page('/en/puzzle/' . $this->automaticPuzzleId));

        // The rows a tap brings there (PuzzleTimesRowsController)
        $this->seedSoloTime($this->seriesLevelPuzzleId, PlayerFixture::PLAYER_WITH_STRIPE, 60);
        $this->seedSoloTime($this->automaticPuzzleId, PlayerFixture::PLAYER_WITH_STRIPE, 60);
        $this->assertSeriesBadge(new Crawler(PuzzleTimesOnScreen::rowsAfterTheFirst($this->browser, $this->seriesLevelPuzzleId)));
        $this->assertEditionBadge(new Crawler(PuzzleTimesOnScreen::rowsAfterTheFirst($this->browser, $this->automaticPuzzleId)));
    }

    public function testLadder(): void
    {
        $ladder = $this->page('/en/ladder/solo/500-pieces');

        $this->assertSeriesBadge($ladder);
        $this->assertEditionBadge($ladder);
    }

    public function testLadderWithTheSharedSnapshot(): void
    {
        $this->useTheSharedBoardSnapshot();
        $this->testLadder();
    }

    /**
     * The rows the full board's "Show more" / gap row add (LadderRowsController, its own row partial): 30 solvers
     * faster than both times put them below the first 25 rows, so only the added rows can show their badges
     */
    public function testTheRowsTheFullBoardAdds(): void
    {
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 30, firstSeconds: 10);

        // A guest: no own rows around the viewer's place, only the top rows and "Show more"
        $crawler = $this->browser->request('GET', '/en/ladder/solo/500-pieces');
        self::assertResponseIsSuccessful();
        $onScreen = new TimesBoardOnScreen($crawler->filter('[data-live-name-value="LadderTable"]'));
        self::assertCount(0, $onScreen->table()->filter(sprintf('a[href="%s"], a[href="%s"]', $this->seriesUrl, $this->editionUrl)), 'The times must stand below the first rows.');

        $onScreen->revealAll($this->browser);
        $this->assertSeriesBadge($onScreen->table());
        $this->assertEditionBadge($onScreen->table());
    }

    /**
     * The puzzle database's "popular now" view (docs/features/puzzle-overview/popular-puzzles.md "Why chip"): series-level
     * picks and times linked to an edition all belong to the series - one chip and one "At events this week" card naming
     * the series, its players counted together (3 series-level + 2 edition + the automatic time of setUp = 6).
     */
    public function testThePopularViewCountsSeriesPicksTowardsTheirSeries(): void
    {
        $link = $this->scenario->link($this->automaticTimeId);
        self::assertNotNull($link['competition_series_id']);
        $players = self::seedPopularPlayers(5);
        self::seedPopularResults($this->automaticPuzzleId, array_slice($players, 0, 3), seriesId: $link['competition_series_id']);
        self::seedPopularResults($this->automaticPuzzleId, array_slice($players, 3), competitionId: $link['competition_id'], seriesId: $link['competition_series_id']);

        self::clearPopularCache();

        try {
            $view = self::getContainer()->get(PopularPuzzles::class)->view(PopularWindow::Week);
            $row = array_values(array_filter($view->list->entries ?? [], fn ($entry): bool => $entry->puzzle->puzzleId === $this->automaticPuzzleId))[0] ?? null;
            self::assertNotNull($row);
            self::assertSame(6, $row->players);
            self::assertSame(PopularChipKind::Event, $row->chip?->kind);
            self::assertSame(PopularEventKind::Series, $row->chip->event?->kind);
            self::assertSame(self::SERIES_LABEL, $row->chip->event->name);

            self::assertCount(1, $view->strips->eventsThisWeek, 'The series and its edition are one card.');
            self::assertSame(self::SERIES_LABEL, $view->strips->eventsThisWeek[0]->event->name);
            self::assertSame(6, $view->strips->eventsThisWeek[0]->players);
        } finally {
            self::clearPopularCache();
        }
    }

    public function testRecentActivity(): void
    {
        $activity = $this->page('/en/recent-activity');

        $this->assertSeriesBadge($activity);
        $this->assertEditionBadge($activity);
    }

    /**
     * The edition's one round shows its results on the edition page, and the series page puts the latest finished
     * edition's top 3 on top (docs/features/events-page/detail-pages.md "Results on the event page"): a time the series
     * pick linked to the edition is there like any other - a series-level one never (it belongs to no round)
     */
    public function testTheEditionAndSeriesPagesShowTheAutomaticallyLinkedTime(): void
    {
        $edition = $this->page($this->editionUrl);
        self::assertCount(1, $edition->filter('[data-event-results-inline]'));
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $edition->filter('[data-event-results-inline]')->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $edition->filter('[data-event-results-inline]')->text());

        $series = $this->page($this->seriesUrl);
        self::assertCount(1, $series->filter('[data-results-preview]'));
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $series->filter('[data-results-preview]')->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $series->filter('[data-results-preview]')->text());
        // The past line's Results tag leads to the edition's results
        self::assertTrue(str_starts_with((string) $series->filter('[data-line-results-link]')->attr('href'), $this->editionUrl . '#'));
    }

    public function testResultDetail(): void
    {
        $this->assertSeriesBadge($this->page('/en/result/' . $this->seriesLevelTimeId));
        $this->assertEditionBadge($this->page('/en/result/' . $this->automaticTimeId));
    }

    /**
     * "Review your results": a second copy of each time (another comment, so not the resend safety net) - the copies
     * name the series of a series-level time, the edition of an automatic one
     */
    public function testDuplicateReview(): void
    {
        $this->add(self::SERIES_LEVEL_USER, $this->seriesLevelPuzzleId, '2026-09-01 21:00:00', $this->seriesIdOf($this->seriesLevelTimeId), 'Saved again');
        $this->add(self::AUTOMATIC_USER, $this->automaticPuzzleId, '2026-10-07 21:00:00', $this->seriesIdOf($this->automaticTimeId), 'Saved again');

        TestingLogin::asPlayer($this->browser, self::SERIES_LEVEL_PLAYER);
        $crawler = $this->browser->request('GET', '/en/review-results');
        self::assertResponseIsSuccessful();
        self::assertSame([self::SERIES_LABEL, self::SERIES_LABEL], $this->copyEvents($crawler));

        TestingLogin::asPlayer($this->browser, self::AUTOMATIC_PLAYER);
        $crawler = $this->browser->request('GET', '/en/review-results');
        self::assertResponseIsSuccessful();
        self::assertSame(['Jam No. 154', 'Jam No. 154'], $this->copyEvents($crawler));
    }

    public function testTimeVerificationCaseCard(): void
    {
        foreach ([$this->seriesLevelTimeId, $this->automaticTimeId] as $timeId) {
            $this->scenario->dispatch(new MarkSolvingTimeSuspiciousDirectly(
                timeId: $timeId,
                decidedById: SeriesEditionScenario::ADMIN_PLAYER_ID,
                note: null,
                reasonCodes: null,
                toldByHand: false,
            ));
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/time-verification?tab=marked');
        self::assertResponseIsSuccessful();
        $text = (string) preg_replace('/\s+/', ' ', $crawler->filter('body')->text());

        self::assertStringContainsString('Event: ' . self::SERIES_LABEL . ' ', $text, 'The series-level time names its series');
        self::assertStringContainsString('Event: Jam No. 154 - Solo 2026-10-07', $text, 'The automatic time names its edition and round');
    }

    private function page(string $url): Crawler
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function assertSeriesBadge(Crawler $crawler): void
    {
        $badges = $crawler->filter(sprintf('a[href="%s"] .lb-event-name', $this->seriesUrl));

        self::assertGreaterThan(0, $badges->count(), 'No series badge for the series-level time.');
        self::assertSame(self::SERIES_LABEL, trim($badges->first()->text()));
    }

    private function assertEditionBadge(Crawler $crawler): void
    {
        $badges = $crawler->filter(sprintf('a[href="%s"] .lb-event-name', $this->editionUrl));

        self::assertGreaterThan(0, $badges->count(), 'No edition badge for the automatic time.');
        self::assertSame(self::EDITION_LABEL, trim($badges->first()->text()));
    }

    /**
     * @return list<string>
     */
    private function copyEvents(Crawler $crawler): array
    {
        return $crawler->filter('[data-testid="duplicate-set"] [data-testid="review-copy-event"]')->each(static fn (Crawler $event): string => trim($event->text()));
    }

    private function seriesIdOf(string $timeId): string
    {
        return (string) $this->scenario->link($timeId)['competition_series_id'];
    }

    private function add(string $userId, string $puzzleId, string $finishedAt, string $seriesId, null|string $comment = null): string
    {
        $timeId = Uuid::uuid7();

        $this->scenario->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: $puzzleId,
            competitionId: null,
            time: $userId === self::SERIES_LEVEL_USER ? '00:15:00' : '00:15:01',
            comment: $comment,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: new DateTimeImmutable($finishedAt),
            firstAttempt: false,
            unboxed: false,
            seriesId: $seriesId,
        ));

        return $timeId->toString();
    }
}
