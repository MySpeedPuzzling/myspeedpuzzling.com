<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\PublishedStanding;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\SeriesEditionScenario;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TrackerlessTimeSeeding;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Results on the event page (docs/features/events-page/detail-pages.md "Results on the event page"): one round with
 * results shows its whole table, an event of several rounds offers "Final standings" and the latest round's top 3 first,
 * a round with results is a card leading to them, the series page puts the latest finished edition's top 3 on top and
 * its past lines' Results tag leads to the results. Nothing of it before the results exist, nothing that names a puzzle
 * its round still keeps secret.
 */
final class EventPageResultsTest extends WebTestCase
{
    use TrackerlessTimeSeeding;

    private const string SEASON_ONE_URL = '/en/series/moonlight-sprint-league/season-one';

    public function testOneRoundWithResultsShowsTheRoundPagesTableOnTheEventPage(): void
    {
        $browser = self::createClient();
        $round = $this->seedTrackerlessEvent(PuzzleFixture::PUZZLE_1000_01);
        $eventUrl = '/en/events/' . self::TRACKERLESS_EVENT_SLUG;
        $roundUrl = $eventUrl . '/results/' . self::TRACKERLESS_ROUND_SLUG;

        // Before results: the page as before - the one round's row, its puzzle linking the puzzle page
        $crawler = $this->get($browser, $eventUrl);
        self::assertCount(0, $crawler->filter('[data-event-results-inline]'));
        self::assertCount(1, $crawler->filter('li.ev-round'));
        self::assertSame('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_01, $crawler->filter('[data-round-puzzle] a.puzzle-row-name')->attr('href'));

        $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_1000_01, 'Puzzle Pals', 3600);
        $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_1000_01, 'Corner Crew', 3000);

        $crawler = $this->get($browser, $eventUrl);
        $inline = $crawler->filter('[data-event-results-inline]');
        self::assertCount(1, $inline);
        self::assertCount(0, $crawler->filter('li.ev-round'), 'the results take the place of the one-row timeline');
        // The #round-<id> anchor the events and series pages link stays
        self::assertCount(1, $inline->filter('#round-' . $round->id->toString()));
        self::assertSame($roundUrl, $inline->filter('[data-round-results-inline]')->attr('data-round-results-inline'));
        // The puzzle card: no link on its picture or name, a small "Puzzle page"
        self::assertSame('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_01, $inline->filter('[data-round-puzzle-page]')->attr('href'));
        self::assertSame('Puzzle page', trim($inline->filter('[data-round-puzzle-page]')->text()));
        self::assertCount(0, $inline->filter('.ev-results-puzzle-image a'));

        // The same rows, in the same order, as the round results page
        $roundPage = $this->get($browser, $roundUrl);
        $rows = static fn (Crawler $page): array => $page->filter('tr[data-round-result-status]')->each(static fn (Crawler $row): string => trim((string) preg_replace('/\s+/', ' ', $row->text())));
        self::assertNotSame([], $rows($roundPage));
        self::assertSame($rows($roundPage), $rows($inline));
        // ... and the round results page itself has no puzzle card left out
        self::assertCount(1, $roundPage->filter('.card.card-body'));

        // A picture kept secret again: the card names the puzzle, neither a link nor its id leads to it
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_1000_01]);
        $card = $this->get($browser, $eventUrl)->filter('[data-event-results-inline] .ev-results-puzzle');
        self::assertCount(1, $card);
        self::assertSame('', $card->attr('data-round-puzzle'));
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_1000_01, $card->outerHtml());
    }

    public function testASecretRoundPuzzleShowsNoResultsAndNoLinksBeforeItsReveal(): void
    {
        $browser = self::createClient();
        $scenario = new SeriesEditionScenario(self::getContainer());
        $seriesId = $scenario->series('Velvet Nights', online: false);
        $day = TestClock::now()->modify('-2 days')->format('Y-m-d');
        $editionId = $scenario->edition($seriesId, 'Velvet Night One', $day);
        $secretPuzzle = $scenario->puzzle('Velvet Comet');
        $roundId = $scenario->round($editionId, RoundCategory::Solo, $day . ' 19:00', puzzleIds: [$secretPuzzle], secret: true);
        // A time on its round (an organiser's entry or an import - nobody can log one through the form before the reveal)
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count, competition_id, competition_round_id)
             VALUES (:id, :player, :puzzle, 1800, " . TestClock::SQL_NOW . " - INTERVAL '2 days', " . TestClock::SQL_NOW . " - INTERVAL '2 days', true, true, 'solo', 1, :competition, :round)",
            ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => $secretPuzzle, 'competition' => $editionId, 'round' => $roundId],
        );

        /** @var array{series_slug: string, edition_slug: string} $slugs */
        $slugs = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT cs.slug AS series_slug, c.slug AS edition_slug FROM competition c INNER JOIN competition_series cs ON cs.id = c.series_id WHERE c.id = :id',
            ['id' => $editionId],
        );

        foreach (['/en/series/' . $slugs['series_slug'] . '/' . $slugs['edition_slug'], '/en/series/' . $slugs['series_slug']] as $url) {
            $crawler = $this->get($browser, $url);
            $content = (string) $browser->getResponse()->getContent();
            self::assertCount(0, $crawler->filter('[data-event-results-inline], [data-results-preview], [data-round-puzzle-results], [data-round-puzzle-page]'), $url);
            self::assertStringNotContainsString('Velvet Comet', $content, $url);
            self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, $url);
        }

        // Revealed: both pages show it - the check above is no accident of the setup
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_round_puzzle SET hide_until_round_starts = false WHERE round_id = :round', ['round' => $roundId]);
        $edition = $this->get($browser, '/en/series/' . $slugs['series_slug'] . '/' . $slugs['edition_slug']);
        self::assertCount(1, $edition->filter('[data-event-results-inline]'));
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $edition->filter('[data-event-results-inline]')->text());
        $series = $this->get($browser, '/en/series/' . $slugs['series_slug']);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $series->filter('[data-results-preview]')->text());
        // The round in plain words, as in the page's other lines: no round has its colour there
        self::assertCount(1, $series->filter('[data-results-preview-round]'));
        self::assertCount(0, $series->filter('[data-results-preview] .ev-round-name'));
    }

    public function testSeveralRoundsOfferFinalStandingsAndTheLatestRoundsTopThreeFirst(): void
    {
        $browser = self::createClient();

        // Without published standings: the top 3 only, the Rounds heading keeps its own links
        $crawler = $this->get($browser, self::SEASON_ONE_URL);
        $first = $crawler->filter('[data-event-results-first]');
        self::assertCount(1, $first);
        self::assertCount(0, $first->filter('[data-final-standings-link]'));
        self::assertCount(1, $first->filter('[data-results-preview]'));
        // The block comes before the rounds
        self::assertStringContainsString('data-event-results-first', explode('data-event-rounds', (string) $browser->getResponse()->getContent(), 2)[0]);

        // A published standing is the main button - and not repeated under the Rounds heading
        PublishedStanding::insert(self::getContainer()->get(Connection::class), EventsPageFixture::EDITION_SPRINT_SEASON, 'overall', 'Overall', 'solo', [EventsPageFixture::ROUND_SPRINT_1, EventsPageFixture::ROUND_SPRINT_2]);
        $crawler = $this->get($browser, self::SEASON_ONE_URL);
        $button = $crawler->filter('[data-event-results-first] [data-final-standings-link]');
        self::assertCount(1, $button);
        self::assertSame('Final standings', trim($button->text()));
        self::assertSame(self::SEASON_ONE_URL . '/standings/overall', $button->attr('href'));
        self::assertCount(1, $crawler->filter('[data-event-standing-link]'), 'once on the page');
    }

    /**
     * The round has three times and the organizer's results two of them: the player's own, the fastest, does not fill the
     * free row
     */
    public function testLatestResultsShowOnlyTheOrganizersResultsWhereTheyExist(): void
    {
        $browser = self::createClient();
        $rows = '[data-results-preview] [data-round-result-status]';
        self::assertCount(1, $this->get($browser, self::SEASON_ONE_URL)->filter($rows));

        $round = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionRound::class, EventsPageFixture::ROUND_SPRINT_1);
        self::assertNotNull($round);
        $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_500_01, 'Puzzle Pals', 2400);
        $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_500_01, 'Corner Crew', 2100);

        $crawler = $this->get($browser, self::SEASON_ONE_URL);
        self::assertSame(['1', '2'], $crawler->filter($rows . ' [data-round-result-rank]')->each(static fn (Crawler $place): string => trim($place->text())));
        self::assertCount(0, $crawler->filter('[data-results-preview] .times-section'));
        // The round's own page shows everybody
        self::assertCount(3, $this->get($browser, self::SEASON_ONE_URL . '/results/sprint-1')->filter('[data-round-result-status]'));
    }

    /**
     * An online event of one day says it at the top: a row repeats it only when its time is of another day. An event of
     * several days does not say which of them its round was on: every row keeps its date.
     */
    #[DataProvider('lastDays')]
    public function testOnTheEventPageARowLeavesOutTheOnlyDayOfTheEvent(null|string $lastDay, int $dates): void
    {
        $browser = self::createClient();
        $round = $this->seedTrackerlessEvent(PuzzleFixture::PUZZLE_1000_01);
        $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_1000_01, 'Puzzle Pals', 3600);
        $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_1000_01, 'Corner Crew', 3000);
        $connection = self::getContainer()->get(Connection::class);
        // 28 February at 20:00 in Toronto: already the next day in UTC and in Prague
        $connection->executeStatement(
            "UPDATE competition SET is_online = true, date_from = '2025-02-28', date_to = :last WHERE slug = :slug",
            ['last' => $lastDay, 'slug' => self::TRACKERLESS_EVENT_SLUG],
        );
        $id = $round->id->toString();
        $connection->executeStatement("UPDATE competition_round SET starts_at = '2025-03-01 01:00:00', timezone = 'America/Toronto' WHERE id = :id", ['id' => $id]);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_at = '2025-02-28' WHERE competition_round_id = :id", ['id' => $id]);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_at = '2025-02-24' WHERE competition_round_id = :id AND seconds_to_solve = 3000", ['id' => $id]);

        $inline = $this->get($browser, '/en/events/' . self::TRACKERLESS_EVENT_SLUG)->filter('[data-event-results-inline]');

        self::assertCount(2, $inline->filter('[data-round-result-status]'));
        $shown = $inline->filter('time.times-fact')->each(static fn (Crawler $time): string => (string) $time->attr('datetime'));
        self::assertCount($dates, $shown);
        self::assertContains('2025-02-24', $shown);
    }

    /**
     * @return iterable<string, array{null|string, int}>
     */
    public static function lastDays(): iterable
    {
        yield 'one day' => ['2025-02-28', 1];
        yield 'one day, no last day given' => [null, 1];
        yield 'several days' => ['2025-03-02', 2];
    }

    /**
     * Nothing above "Latest results" says the round's day, so its rows keep theirs; the round's page says it at the top
     */
    public function testLatestResultsKeepTheDayTheRoundsPageLeavesOut(): void
    {
        $browser = self::createClient();
        $day = 'time.times-fact';

        foreach ([self::SEASON_ONE_URL, '/en/series/moonlight-sprint-league'] as $url) {
            $rows = $this->get($browser, $url)->filter('[data-results-preview] [data-round-result-status]');
            self::assertGreaterThan(0, $rows->count());
            self::assertSameSize($rows, $rows->filter($day), $url);
        }

        $rows = $this->get($browser, self::SEASON_ONE_URL . '/results/sprint-1')->filter('[data-round-result-status]');
        self::assertGreaterThan(0, $rows->count());
        self::assertCount(0, $rows->filter($day));
    }

    /**
     * One solid button on the page: the header's, or without one there "Final standings"
     */
    public function testFinalStandingsAreSolidOnlyWhereTheHeaderHasNoSolidButton(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $rounds = [EventsPageFixture::ROUND_SPRINT_1, EventsPageFixture::ROUND_SPRINT_2];
        PublishedStanding::insert($database, EventsPageFixture::EDITION_SPRINT_SEASON, 'overall', 'Overall', 'solo', $rounds);
        $solid = fn (): array => $this->get($browser, self::SEASON_ONE_URL)->filter('.ev-detail .btn-primary')->each(static fn (Crawler $button): string => trim($button->text()));

        // Still going on
        self::assertSame(["I'm going!"], $solid());

        // Over: a guest cannot add a time
        $database->executeStatement(
            'UPDATE competition SET date_from = ' . TestClock::SQL_NOW . " - interval '90 days', date_to = " . TestClock::SQL_NOW . " - interval '2 days' WHERE id = :id",
            ['id' => EventsPageFixture::EDITION_SPRINT_SEASON],
        );
        $database->executeStatement(
            'UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - interval '20 days' WHERE competition_id = :id AND starts_at > " . TestClock::SQL_NOW . " - interval '3 days'",
            ['id' => EventsPageFixture::EDITION_SPRINT_SEASON],
        );
        self::assertSame(['Final standings'], $solid());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame(['Add a solve'], $solid());

        // Of several standings none is the main one
        PublishedStanding::insert($database, EventsPageFixture::EDITION_SPRINT_SEASON, 'pairs', 'Pairs', 'duo', $rounds);
        $browser->restart();
        self::assertSame([], $solid());
    }

    public function testTheSeriesPagesPastLinesLeadStraightToTheResults(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->get($browser, '/en/series/moonlight-sprint-league');

        // Season One's first session is over and has a result: its podium on top, its past line's Results a link
        self::assertCount(1, $crawler->filter('[data-results-preview]'));
        self::assertSame(self::SEASON_ONE_URL . '/results/sprint-1', $crawler->filter('[data-results-preview] [data-results-preview-all]')->attr('href'));
        $link = $crawler->filter('[data-series-past] [data-line-results-link]');
        self::assertGreaterThanOrEqual(1, $link->count());
        self::assertStringStartsWith(self::SEASON_ONE_URL, (string) $link->first()->attr('href'));
    }

    private function get(KernelBrowser $browser, string $url): Crawler
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
