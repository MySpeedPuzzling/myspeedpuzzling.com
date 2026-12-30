<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\DeclaredAdvancementStep;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\PublishedStanding;
use SpeedPuzzling\Web\Tests\DataFixtures\EventDetailFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PartnerFinderFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TrackerlessTimeSeeding;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The series, edition and event pages cost a fixed number of statements (docs/features/events-page/detail-pages-plan.md
 * 1.10), measured on the foundation's skeleton and pinned exactly - a higher number is a bug to explain, not a new
 * number. The second request is counted (the first warms the caches). Signed in adds what every signed-in request loads
 * (account, profile, unread conversations, unread notifications) and the permissions statement the voters share.
 *
 * Series: the series (sections flag inside), its occurrences in one statement, the going counts of the coming ones
 * (none without any); signed in + the viewer's going/follow rows + permissions.
 * Edition and event: the event, rounds with their puzzles, visibility, puzzles outside the rounds, difficulty, statuses,
 * results per round (public, a slugged round), attendance with the follow flag, offers, participants. An event with a
 * partner finder (docs/features/partner-finder.md "Part B") adds GetPartnerCardData for a signed-in player - one
 * statement, the closed-card flag included - and nothing for a guest (a plain link) or where it cannot have one.
 */
final class DetailPagesQueryBudgetTest extends WebTestCase
{
    use QueryCountAssertions;
    use TrackerlessTimeSeeding;

    private const string HARBOR = '/en/series/harbor-jigsaw-nights';
    // Season One's first session (Sprint 1) is over and has a result: the series page's podium
    private const string MOONLIGHT = '/en/series/moonlight-sprint-league';
    private const string SUMMIT = '/en/series/summit-puzzle-league';
    private const string SEASON_ONE = '/en/series/moonlight-sprint-league/season-one';
    private const string HILLTOP = '/en/events/hilltop-puzzle-weekend';
    private const string PARTNER_FINDER_OPEN = '/en/events/' . PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN_SLUG;

    /**
     * @return iterable<string, array{string, null|string, int}>
     */
    public static function providePages(): iterable
    {
        // The series, its occurrences, the going counts (2026-10-08: 3, the old page 4)
        yield 'series, guest' => [self::HARBOR, null, 3];
        // + the viewer's going/follow rows, the permissions statement and the signed-in overhead (5 since 2026-12-11:
        // + the Puzzled 2026 menu row's solve check, PuzzledStoryAvailability - admins paid it from 2026-12-09)
        yield 'series, player' => [self::HARBOR, PlayerFixture::PLAYER_REGULAR, 9];
        // The same for an admin: the navbar's XP ring reads the viewer's own profile row (no query of its own)
        yield 'series, organiser' => [self::HARBOR, PlayerFixture::PLAYER_ADMIN, 9];
        // Nothing coming: no going counts
        yield 'series without editions, guest' => [self::SUMMIT, null, 2];
        yield 'series without editions, player' => [self::SUMMIT, PlayerFixture::PLAYER_REGULAR, 8];
        // The old edition page + results per round, + the Results block's top 3 of the latest finished round (Sprint 1,
        // solo times: GetRoundResults' one statement - detail-pages.md "Results on the event page", 2026-12)
        yield 'edition, guest' => [self::SEASON_ONE, null, 13];
        // + the signed-in overhead (5), statuses, attendance and the permissions statement, and - Season One has begun -
        // "Were you there? Link my results" (LinkMyResultsEntry, one count over the viewer's own times; none for a guest
        // or an event that has not started - Hilltop below)
        yield 'edition, player' => [self::SEASON_ONE, PlayerFixture::PLAYER_REGULAR, 21];
        // + an organiser of an online event: which of its rounds use online timing, for their "Start timer" (one statement
        // per event - OnlineRoundTools, join-link.md "As built: Start timer where organisers look")
        yield 'edition, organiser' => [self::SEASON_ONE, PlayerFixture::PLAYER_ADMIN, 22];
        // Below the old wjpc-2024 page (16): round puzzles are no longer read a second time; the marketplace card's one.
        // Hilltop has a pairs round in person: a partner finder - its card's one statement for a signed-in player only
        yield 'event, guest' => [self::HILLTOP, null, 12];
        yield 'event, player' => [self::HILLTOP, PlayerFixture::PLAYER_REGULAR, 20];
        yield 'event, organiser' => [self::HILLTOP, PlayerFixture::PLAYER_ADMIN, 20];
    }

    #[DataProvider('providePages')]
    public function testThePageCost(string $url, null|string $playerId, int $statements): void
    {
        $browser = self::createClient();

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        self::assertSame($statements, $this->measure($browser, $url), ($playerId ?? 'guest') . ' ' . $url);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideMaintainerPages(): iterable
    {
        // A non-admin organiser: maintainer of both series (Season One is edited through its series), creator of the
        // one-time event - the same statements as an admin, the permissions statement answers both
        yield 'series, maintainer' => [self::HARBOR, 9];
        yield 'edition, series maintainer' => [self::SEASON_ONE, 22];
        yield 'event, creator' => [self::HILLTOP, 20];
    }

    #[DataProvider('provideMaintainerPages')]
    public function testThePageCostForANonAdminOrganiser(string $url, int $statements): void
    {
        $browser = self::createClient();

        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);
        $organiser = PlayerFixture::PLAYER_WITH_FAVORITES;

        foreach ([EventsPageFixture::SERIES_HARBOR_NIGHTS, EventsPageFixture::SERIES_SPRINT_LEAGUE] as $seriesId) {
            $connection->executeStatement(
                'INSERT INTO competition_series_maintainer (competition_series_id, player_id) VALUES (:series, :player)',
                ['series' => $seriesId, 'player' => $organiser],
            );
        }

        $connection->executeStatement(
            'UPDATE competition SET added_by_player_id = :player WHERE id = :id',
            ['player' => $organiser, 'id' => EventDetailFixture::COMPETITION_HILLTOP_WEEKEND],
        );

        TestingLogin::asPlayer($browser, $organiser);

        self::assertSame($statements, $this->measure($browser, $url), 'maintainer ' . $url);
        self::assertCount(1, $browser->getCrawler()->filter('.ev-detail-actions .ev-manage'), 'the organiser gets the header menu');
    }

    /**
     * The partner finder (docs/features/partner-finder.md "Part B"): the card costs a signed-in player exactly one
     * statement, a guest none; an event that cannot have a finder (all rounds solo - the PHP pre-check) none for anybody
     */
    public function testThePartnerFinderCostsOneStatementForAPlayerOnly(): void
    {
        $browser = self::createClient();

        $guest = $this->measure($browser, self::PARTNER_FINDER_OPEN);
        self::assertCount(0, $browser->getCrawler()->filter('[data-testid="partner-card"]'), 'no card for a guest');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $player = $this->measure($browser, self::PARTNER_FINDER_OPEN);
        self::assertCount(1, $browser->getCrawler()->filter('[data-testid="partner-card"]'));

        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE competition_round SET category = 'solo' WHERE competition_id = :id",
            ['id' => PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN],
        );

        $playerWithoutFinder = $this->measure($browser, self::PARTNER_FINDER_OPEN);
        self::assertCount(0, $browser->getCrawler()->filter('[data-testid="partner-card"], [data-partner-finder-button]'));
        self::assertSame($player - 1, $playerWithoutFinder, 'the card is the one statement');

        $browser->getCookieJar()->clear();
        self::assertSame($guest, $this->measure($browser, self::PARTNER_FINDER_OPEN), 'a guest pays nothing for the link');
    }

    /**
     * The puzzles people bring (docs/features/collections/event-collections.md): an event without a list pays nothing for
     * the question (it rides on the event's own statement - the numbers above), one with a list exactly two statements, the
     * collection and its puzzles with everybody who brings them, however many there are. On a series page, which reads nobody's
     * statuses, a signed-in player pays one more: their own times on these puzzles, for the puzzle's card.
     */
    public function testACollectionCostsTwoStatementsHoweverManyPuzzlesAreInIt(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $targets = [
            self::HILLTOP => fn (): string => EventCollectionSeeding::ofEvent($connection, EventDetailFixture::COMPETITION_HILLTOP_WEEKEND, 'everybody'),
            self::SEASON_ONE => fn (): string => EventCollectionSeeding::ofSeries($connection, EventsPageFixture::SERIES_SPRINT_LEAGUE, 'everybody'),
            self::HARBOR => fn (): string => EventCollectionSeeding::ofSeries($connection, EventsPageFixture::SERIES_HARBOR_NIGHTS, 'everybody'),
        ];

        foreach ($targets as $url => $turnOn) {
            $without = $this->measure($browser, $url);
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $signedInWithout = $this->measure($browser, $url);
            $collectionId = $turnOn();

            foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE] as $playerId) {
                foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_9000] as $puzzleId) {
                    EventCollectionSeeding::entry($connection, $collectionId, $playerId, $puzzleId);
                }
            }

            self::assertSame($signedInWithout + ($url === self::HARBOR ? 3 : 2), $this->measure($browser, $url), $url);
            $browser->getCookieJar()->clear();
            self::assertSame($without + 2, $this->measure($browser, $url), $url);
            self::assertSelectorCount(3, '[data-event-collection] [data-event-puzzle]');
        }
    }

    /**
     * A full list (everybody brings everything) costs the statements of one with a single entry on every page of it - the
     * list, its next step, the adding page, "Pick one for us" and the event's page: nothing is asked per entry or person.
     */
    public function testAFullCollectionCostsWhatOneWithASingleEntryDoes(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $collectionId = EventCollectionSeeding::ofEvent($connection, EventDetailFixture::COMPETITION_HILLTOP_WEEKEND, 'everybody');
        EventCollectionSeeding::entry($connection, $collectionId, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::PUZZLE_500_01);
        $list = '/en/event-puzzles/' . $collectionId;
        // Seven: the account, the profile and three of the header, then the collection and its puzzles
        $budgets = [
            self::HILLTOP => null,
            $list => 7,
            $list . '/add' => 7,
            '/en/what-to-solve-next?event_collection=' . $collectionId . '&seed=abcd1234' => 9,
        ];
        $before = [];
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach ($budgets as $url => $budget) {
            $before[$url] = $this->measure($browser, $url);

            if ($budget !== null) {
                self::assertLessThanOrEqual($budget, $before[$url], $url);
            }
        }

        $entries = EventCollectionSeeding::everybodyBringsEverything($connection, $collectionId);
        self::assertGreaterThan(500, $entries);

        foreach ($before as $url => $count) {
            self::assertSame($count, $this->measure($browser, $url), $url);
        }

        // One step of 60 at a time; "Show more" answers with the new cards alone
        $crawler = $browser->request('GET', $list);
        self::assertCount(60, $crawler->filter('[data-event-puzzle]'));
        $more = $crawler->filter('turbo-frame#event-collection-from-60 a')->attr('href');
        self::assertSame($list . '?from=60', $more);
        $next = $browser->request('GET', $more, server: ['HTTP_TURBO_FRAME' => 'event-collection-from-60']);
        self::assertSelectorNotExists('h1');
        self::assertGreaterThan(0, $next->filter('turbo-frame#event-collection-from-60 [data-event-puzzle]')->count());
        $ids = static fn (Crawler $page): array => $page->filter('[data-event-puzzle]')->each(static fn (Crawler $card): string => (string) $card->attr('data-event-puzzle'));
        self::assertSame([], array_intersect($ids($crawler), $ids($next)));
        $browser->request('GET', $list . '?from=60000');
        self::assertResponseRedirects($list);
    }

    /**
     * Published standings (competition toolkit A7) ride on the event's own statement (GetCompetitionEvents::byId()): the
     * event and edition pages link them for no statement of their own.
     */
    public function testPublishedStandingsAddNoStatementToTheEventAndEditionPages(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        foreach ([self::HILLTOP => 'hilltop-puzzle-weekend', self::SEASON_ONE => 'season-one'] as $url => $slug) {
            $before = $this->measure($browser, $url);
            /** @var array{competition_id: string, round_id: string, category: string} $round */
            $round = $database->fetchAssociative(
                'SELECT c.id AS competition_id, r.id AS round_id, r.category FROM competition c INNER JOIN competition_round r ON r.competition_id = c.id WHERE c.slug = :slug ORDER BY r.starts_at LIMIT 1',
                ['slug' => $slug],
            );
            PublishedStanding::insert($database, $round['competition_id'], 'overall', 'Overall', $round['category'], [$round['round_id']]);

            self::assertSame($before, $this->measure($browser, $url), 'a published standing must not add statements: ' . $url);
            self::assertSelectorExists('[data-event-standing-link]');
        }
    }

    /**
     * The bracket link (competition toolkit A9) rides on the event's own statement too (the rounds of its declared
     * advancement steps, GetCompetitionEvents::byId()): the event and edition pages link it for no statement of their own.
     */
    public function testDeclaredAdvancementStepsAddNoStatementToTheEventAndEditionPages(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        foreach ([self::HILLTOP => 'hilltop-puzzle-weekend', self::SEASON_ONE => 'season-one'] as $url => $slug) {
            $this->measure($browser, $url);
            self::assertSelectorNotExists('[data-event-bracket-link]');
            /** @var array{competition_id: string, round_id: string, category: string} $round */
            $round = $database->fetchAssociative(
                'SELECT c.id AS competition_id, r.id AS round_id, r.category FROM competition c INNER JOIN competition_round r ON r.competition_id = c.id WHERE c.slug = :slug ORDER BY r.starts_at LIMIT 1',
                ['slug' => $slug],
            );
            $finalId = Uuid::uuid7()->toString();
            $database->executeStatement(
                "INSERT INTO competition_round (id, competition_id, name, starts_at, category) SELECT :id, competition_id, 'Bracket final', starts_at + INTERVAL '1 hour', category FROM competition_round WHERE id = :round",
                ['id' => $finalId, 'round' => $round['round_id']],
            );
            $withRound = $this->measure($browser, $url);
            DeclaredAdvancementStep::insert($database, $round['competition_id'], [$round['round_id']], [$finalId]);

            self::assertSame($withRound, $this->measure($browser, $url), 'declared advancement steps must not add statements: ' . $url);
            self::assertSelectorExists('[data-event-bracket-link]');
        }
    }

    /**
     * The competitor list link (competition toolkit v2) rides on the event's own statement (`c.*` of
     * GetCompetitionEvents::byId() carries competitor_pages): the event and edition pages link it for no statement of
     * their own - and without competitor pages there is no link.
     */
    public function testCompetitorPagesOnAddNoStatementToTheEventAndEditionPages(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        foreach ([self::HILLTOP => 'hilltop-puzzle-weekend', self::SEASON_ONE => 'season-one'] as $url => $slug) {
            $before = $this->measure($browser, $url);
            self::assertSelectorNotExists('[data-event-competitors-link]');
            $database->executeStatement('UPDATE competition SET competitor_pages = true WHERE slug = :slug', ['slug' => $slug]);

            self::assertSame($before, $this->measure($browser, $url), 'competitor pages on must not add statements: ' . $url);
            self::assertSelectorExists('[data-event-competitors-link]');
        }
    }

    /**
     * One round with results (docs/features/events-page/detail-pages.md "Results on the event page"): the event page
     * shows its whole table, read like its round results page reads it - the round's puzzles another round keeps secret
     * (GetRoundPuzzlesHeldElsewhere) and its results (GetRoundResults, the anonymous teams' members need no statement).
     * Before results exist nothing more is read.
     */
    public function testOneRoundsResultsOnTheEventPageCostTwoStatements(): void
    {
        $browser = self::createClient();
        $round = $this->seedTrackerlessEvent(PuzzleFixture::PUZZLE_1000_01);
        $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_1000_01, 'Puzzle Pals', 3600);
        $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_1000_01, 'Corner Crew', 3000);
        $url = '/en/events/' . self::TRACKERLESS_EVENT_SLUG;

        $withResults = $this->measure($browser, $url);
        self::assertSelectorExists('[data-event-results-inline]');

        // The same event before anybody's result was linked to its round
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET competition_round_id = NULL WHERE competition_round_id = :round',
            ['round' => $round->id->toString()],
        );
        $withoutResults = $this->measure($browser, $url);
        self::assertSelectorNotExists('[data-event-results-inline]');
        self::assertSame($withoutResults + 2, $withResults, 'the inline results: secret-elsewhere check + results');
    }

    /**
     * The series page's podium (detail-pages.md "Results on the event page"): the latest finished session with results
     * (Season One's Sprint 1) - its edition's rounds (GetEditionRounds: the rounds, their puzzles) and the round's results,
     * three statements; a series without a
     * finished session with results reads nothing (Harbor above keeps 3/9)
     */
    public function testTheSeriesPodiumCostsThreeStatements(): void
    {
        $browser = self::createClient();
        $measured = [];

        foreach (['with', 'without'] as $state) {
            if ($state === 'without') {
                // Sprint 1 without its result: no session with results, no podium, nothing read for it
                self::getContainer()->get(Connection::class)->executeStatement(
                    'UPDATE puzzle_solving_time SET competition_round_id = NULL WHERE competition_round_id = :round',
                    ['round' => EventsPageFixture::ROUND_SPRINT_1],
                );
            }

            $browser->getCookieJar()->clear();
            $measured[$state]['guest'] = $this->measure($browser, self::MOONLIGHT);
            self::assertCount($state === 'with' ? 1 : 0, $browser->getCrawler()->filter('[data-results-preview]'));

            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $measured[$state]['player'] = $this->measure($browser, self::MOONLIGHT);
            self::assertCount($state === 'with' ? 1 : 0, $browser->getCrawler()->filter('[data-results-preview]'));
        }

        foreach (['guest', 'player'] as $who) {
            self::assertSame($measured['without'][$who] + 3, $measured['with'][$who], $who . ': the podium is its edition\'s rounds (rounds + their puzzles) + the round\'s results');
        }
    }

    public function testTenMoreEditionsAddNoStatementToTheSeriesPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $before = $this->measure($browser, self::HARBOR);

        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);

        for ($i = 1; $i <= 10; $i++) {
            $editionId = Uuid::uuid7()->toString();
            $connection->executeStatement(
                "INSERT INTO competition (id, name, slug, series_id, is_online, created_at)
                 VALUES (:id, :name, :slug, :series, true, " . TestClock::SQL_NOW . ")",
                ['id' => $editionId, 'name' => 'Budget session ' . $i, 'slug' => 'budget-session-' . $i, 'series' => EventsPageFixture::SERIES_HARBOR_NIGHTS],
            );

            // Two rounds a month apart - two sessions each
            foreach ([20, 50] as $days) {
                $connection->executeStatement(
                    "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug)
                     VALUES (:id, :competition, :name, 60, " . TestClock::SQL_NOW . " + make_interval(days => :days), :slug)",
                    ['id' => Uuid::uuid7()->toString(), 'competition' => $editionId, 'name' => 'Round ' . $days, 'days' => $days + $i, 'slug' => 'round-' . $days],
                );
            }
        }

        self::assertSame($before, $this->measure($browser, self::HARBOR), 'ten more editions must not add statements');
        self::assertGreaterThanOrEqual(20, $browser->getCrawler()->filter('[data-series-edition]')->count(), 'every session is listed');
    }

    /**
     * A series with 200+ editions (docs/features/events-page/high-frequency-series.md): the filter bar, the month
     * sections, the round puzzle names and the capped JSON-LD come from the same statements - pinned like any series
     */
    public function testTwoHundredEditionsCostWhatTwoCost(): void
    {
        $browser = self::createClient();
        $small = WeeklySeriesSeed::create(self::getContainer(), past: 1, upcoming: 1);
        $large = WeeklySeriesSeed::create(self::getContainer(), past: 200, upcoming: 3);

        self::assertSame(3, $this->measure($browser, '/en/series/' . $small['slug']), 'guest, two editions');
        self::assertSame(3, $this->measure($browser, '/en/series/' . $large['slug']), 'guest, 203 editions');
        self::assertCount(1, $browser->getCrawler()->filter('[data-series-filter-target="bar"]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertSame(9, $this->measure($browser, '/en/series/' . $small['slug']), 'player, two editions');
        self::assertSame(9, $this->measure($browser, '/en/series/' . $large['slug']), 'player, 203 editions');
        self::assertCount(1, $browser->getCrawler()->filter('[data-series-add-time]'));
    }

    public function testSixMoreRoundsWithPuzzlesAddNoStatementToTheEditionPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $before = $this->measure($browser, self::SEASON_ONE);

        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);
        $puzzles = [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_1000_03, PuzzleFixture::PUZZLE_1500_01, PuzzleFixture::PUZZLE_1500_02, PuzzleFixture::PUZZLE_2000];

        foreach ($puzzles as $i => $puzzleId) {
            $roundId = Uuid::uuid7()->toString();
            $connection->executeStatement(
                "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, timezone)
                 VALUES (:id, :competition, :name, 60, " . TestClock::SQL_NOW . " + make_interval(days => :days), :slug, 'America/New_York')",
                ['id' => $roundId, 'competition' => EventsPageFixture::EDITION_SPRINT_SEASON, 'name' => 'Extra ' . $i, 'days' => 80 + 30 * $i, 'slug' => 'extra-' . $i],
            );
            $connection->executeStatement(
                'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id) VALUES (:id, :round, :puzzle)',
                ['id' => Uuid::uuid7()->toString(), 'round' => $roundId, 'puzzle' => $puzzleId],
            );
        }

        self::assertSame($before, $this->measure($browser, self::SEASON_ONE), 'six more rounds with puzzles must not add statements');
        self::assertCount(10, $browser->getCrawler()->filter('.ev-round'));
    }

    private function measure(KernelBrowser $browser, string $url): int
    {
        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->queryCount($browser);
    }
}
