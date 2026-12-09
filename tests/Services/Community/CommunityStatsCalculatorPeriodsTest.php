<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Community;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\Community\CommunityStatsCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The Community page's facts per scope and period (docs/features/home-feed/phase-1-community.md, community_period_stats).
 * Countries no fixture player lives in (Iceland, Portugal, New Zealand) keep the numbers exact; the world is compared
 * before and after. The clock is frozen at TestClock::FROZEN_NOW (Wednesday 2026-10-14 12:00 UTC): the week is
 * 7-14 Oct, the month 14 Sep - 14 Oct, last month September 2026 (five Tuesdays and Wednesdays, four Sundays).
 * Results are stored as production stores them: finished_at a calendar day at 00:00 (never converted), tracked_at the
 * moment. Month's busiest weekday looks at the last 28 full days (16 Sep - 13 Oct).
 */
final class CommunityStatsCalculatorPeriodsTest extends KernelTestCase
{
    private Connection $database;
    private CommunityStatsCalculator $calculator;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->calculator = self::getContainer()->get(CommunityStatsCalculator::class);
    }

    public function testAPairCountsOnceInTheWorldAndOnceInEachCountryWithTheSameTime(): void
    {
        $this->recalculate();
        $worldBefore = $this->row('world', 'week');

        $iceland = $this->player('is');
        $portugal = $this->player('pt');
        $this->addResult(tracker: $iceland, at: '2026-10-12 10:00:00', seconds: 3600, type: 'duo', members: [$iceland, $portugal]);

        $this->recalculate();

        foreach (['is', 'pt'] as $scope) {
            $row = $this->row($scope, 'week');
            self::assertSame(1, $row['puzzles'], $scope);
            self::assertSame(500, $row['pieces'], $scope);
            self::assertSame(3600, $row['seconds'], $scope);
            self::assertSame(1, $row['puzzlers'], $scope);
            self::assertSame(1, $this->row($scope, 'month')['puzzles'], $scope);
            self::assertSame(0, $this->row($scope, 'last_month')['puzzles'], $scope);
            self::assertSame(1, $this->row($scope, 'all_time')['puzzles'], $scope);
        }

        $world = $this->row('world', 'week');
        self::assertSame($worldBefore['puzzles'] + 1, $world['puzzles']);
        self::assertSame($worldBefore['seconds'] + 3600, $world['seconds']);
        self::assertSame($worldBefore['puzzlers'] + 2, $world['puzzlers']);
    }

    public function testAnImportedResultCountsInTheWorldAndCreditsItsRegisteredMember(): void
    {
        $this->recalculate();
        $worldBefore = $this->row('world', 'month');

        $member = $this->player('is');
        $this->addResult(tracker: null, at: '2026-10-01 10:00:00', seconds: 2000, type: 'duo', members: [$member], anonymousMembers: ['Somebody Typed In']);

        $this->recalculate();

        self::assertSame($worldBefore['puzzles'] + 1, $this->row('world', 'month')['puzzles']);
        self::assertSame(1, $this->row('is', 'month')['puzzles']);
        self::assertSame(1, $this->row('is', 'month')['puzzlers']);
        self::assertSame(1, self::int($this->database->fetchOne('SELECT solves30d FROM community_player_stats WHERE player_id = ?', [$member])));
    }

    public function testSuspiciousNeverAndUnfinishedOnlyWithItsPiecesAndTime(): void
    {
        $iceland = $this->player('is');
        $this->addResult(tracker: $iceland, at: '2026-10-12 10:00:00', seconds: 1000, suspicious: true);
        $this->addResult(tracker: $iceland, at: '2026-10-12 11:00:00', seconds: null, piecesPlaced: 200, secondsSpent: 900);

        $this->recalculate();

        $row = $this->row('is', 'week');
        self::assertSame(0, $row['puzzles']);
        self::assertSame(200, $row['pieces']);
        self::assertSame(900, $row['seconds']);
        self::assertSame(0, $row['puzzlers'], 'an unfinished result is no finished result');
        self::assertNull($row['busiest_day']);
        self::assertNull($row['favourite_pieces']);
    }

    public function testDatePrecisionDecidesTheWindows(): void
    {
        $iceland = $this->player('is');
        // Known to September only: in last month, in no 7/30-day window
        $this->addResult(tracker: $iceland, at: '2026-09-01 00:00:00', seconds: 1000, precision: 'month');
        // Known to its year only: all time only
        $this->addResult(tracker: $iceland, at: '2026-01-01 00:00:00', seconds: 1000, precision: 'year');

        $this->recalculate();

        self::assertSame(0, $this->row('is', 'week')['puzzles']);
        self::assertSame(0, $this->row('is', 'month')['puzzles']);
        self::assertSame(1, $this->row('is', 'last_month')['puzzles']);
        self::assertSame(2, $this->row('is', 'all_time')['puzzles']);
        self::assertSame('2026-01-01 00:00:00', $this->row('is', 'all_time')['period_start'], 'All time starts at the first result');
    }

    public function testThePreviousWindowIsStoredForTheDeltas(): void
    {
        // Week 7-14 Oct (previous: 30 Sep 12:00 - 7 Oct 12:00), month 14 Sep - 14 Oct (previous: 15 Aug - 14 Sep),
        // last month September (previous: August)
        $iceland = $this->player('is');
        $member = $this->player('is');
        $portugal = $this->player('pt');
        $this->player('is', registeredAt: '2026-10-01 10:00:00', withAccount: true);

        $this->addResult(tracker: $iceland, at: '2026-10-10 10:00:00', seconds: 1000);
        $this->addResult(tracker: $iceland, at: '2026-10-03 10:00:00', seconds: 1000);
        // A pair tracked from Portugal with a registered Icelandic member: one result in each country, both people
        $this->addResult(tracker: $portugal, at: '2026-10-02 10:00:00', seconds: 1000, type: 'duo', members: [$portugal, $member]);
        $this->addResult(tracker: $iceland, at: '2026-08-20 10:00:00', seconds: 1000);

        $this->recalculate();

        $week = $this->previous('is', 'week');
        self::assertSame(2, $week['prev_puzzles']);
        self::assertSame(1000, $week['prev_pieces']);
        self::assertSame(2000, $week['prev_seconds']);
        self::assertSame(2, $week['prev_puzzlers'], 'the tracker and the registered pair member');
        self::assertSame(1, $week['prev_new_puzzlers']);
        self::assertNull($week['prev_countries'], 'countries are the world\'s');

        self::assertSame(1, $this->previous('pt', 'week')['prev_puzzles']);
        self::assertSame(1, $this->previous('pt', 'week')['prev_puzzlers']);

        $month = $this->previous('is', 'month');
        self::assertSame(1, $month['prev_puzzles']);
        self::assertSame(1, $month['prev_puzzlers']);

        self::assertSame(1, $this->previous('is', 'last_month')['prev_puzzles'], 'August, before September');

        $allTime = $this->previous('is', 'all_time');
        self::assertNull($allTime['prev_puzzles']);
        self::assertNull($allTime['prev_puzzlers']);
    }

    public function testThePreviousWindowCountsOnlyWhatWasLoggedBackThen(): void
    {
        // Logged today for a puzzle finished on 3 Oct (the previous week): today's week does not know it as its own,
        // and the previous week as the page showed it on 7 Oct did not know it yet - it would make every week look
        // like a decline against a previous week that had longer to fill up
        $iceland = $this->player('is');
        $this->addResult(tracker: $iceland, at: '2026-10-10 10:00:00', seconds: 1000);
        $this->addResult(tracker: $iceland, at: '2026-10-08 10:00:00', seconds: 1000, trackedAt: '2026-10-14 09:00:00');
        $this->addResult(tracker: $iceland, at: '2026-10-03 10:00:00', seconds: 1000, trackedAt: '2026-10-14 09:00:00');
        // Finished on 2 Oct, logged on 6 Oct: known one week ago
        $this->addResult(tracker: $iceland, at: '2026-10-02 10:00:00', seconds: 1000, trackedAt: '2026-10-06 20:00:00');
        // Finished 25 Aug, logged 20 Sep: in the previous month's window, but logged after 14 Sep
        $this->addResult(tracker: $iceland, at: '2026-08-25 10:00:00', seconds: 1000, trackedAt: '2026-09-20 10:00:00');

        $this->recalculate();

        $week = $this->previous('is', 'week');
        self::assertSame(1, $week['prev_puzzles'], 'only the 2 Oct result was logged by 7 Oct');
        self::assertSame(1, $week['prev_puzzlers']);
        // Late-logged results count in today's windows: 10 Oct, and 8 Oct logged today
        self::assertSame(2, $this->row('is', 'week')['puzzles']);
        self::assertSame(4, $this->row('is', 'month')['puzzles']);
        self::assertSame(0, $this->previous('is', 'month')['prev_puzzles'], 'logged after 14 Sep');
        self::assertSame(0, $this->previous('is', 'month')['prev_puzzlers']);
        // August as September 14 saw it: the 25 Aug result was not logged yet
        self::assertSame(0, $this->previous('is', 'last_month')['prev_puzzles']);
    }

    public function testTheWindowIsStoredWithTheNumbers(): void
    {
        $this->player('is');
        $this->recalculate();

        $lastMonth = $this->row('is', 'last_month');
        self::assertSame('2026-09-01 00:00:00', $lastMonth['period_start']);
        self::assertSame('2026-10-01 00:00:00', $lastMonth['period_end']);

        $week = $this->row('is', 'week');
        self::assertSame('2026-10-07 12:00:00', $week['period_start']);
        self::assertSame(TestClock::FROZEN_NOW, $week['period_end']);

        // A run on the 1st stores the month that just closed, with its own bounds
        $this->calculator->recalculate(new \DateTimeImmutable('2026-11-01 00:05:00'));
        $closed = $this->row('is', 'last_month');
        self::assertSame('2026-10-01 00:00:00', $closed['period_start']);
        self::assertSame('2026-11-01 00:00:00', $closed['period_end']);
    }

    public function testBusiestDayOfAWeekIsTheResultsOwnFinishedDayNeverConverted(): void
    {
        // Toronto is west of UTC: a finished day stored as 00:00 must not become the evening before
        $canada = $this->player('ca');
        $this->addResult(tracker: $canada, at: '2026-10-11 00:00:00', seconds: 1000);
        $this->addResult(tracker: $canada, at: '2026-10-11 00:00:00', seconds: 1000);
        $this->addResult(tracker: $canada, at: '2026-10-10 00:00:00', seconds: 1000);

        $this->recalculate();

        $row = $this->row('ca', 'week');
        self::assertSame('2026-10-11', $row['busiest_day']);
        self::assertNull($row['busiest_weekday']);
        self::assertSame('2.00', $row['busiest_puzzles']);
    }

    public function testBusiestDayOfAResultWithoutAFinishedDayIsItsTrackedMomentInTheCountrysOwnTimeZone(): void
    {
        $newZealand = $this->player('nz');
        // Saturday 10 Oct 20:00 UTC = Sunday 11 Oct 09:00 in Auckland
        $this->addResult(tracker: $newZealand, at: '2026-10-10 20:00:00', seconds: 1000, withFinishedDay: false);
        $this->addResult(tracker: $newZealand, at: '2026-10-10 21:00:00', seconds: 1000, withFinishedDay: false);
        // A finished day stays its own day, whatever the zone
        $this->addResult(tracker: $newZealand, at: '2026-10-12 21:00:00', seconds: 1000);

        $this->recalculate();

        $row = $this->row('nz', 'week');
        self::assertSame('2026-10-11', $row['busiest_day']);
        self::assertSame('2.00', $row['busiest_puzzles']);
    }

    public function testBusiestWeekdayOfTheMonthCountsTheLast28FullDays(): void
    {
        $iceland = $this->player('is');

        // The 30-day window starts on Monday 14 Sep at 12:00, so that Monday holds no finished day: Mondays may not be
        // divided by five. The last 28 full days (16 Sep - 13 Oct) hold every weekday four times.
        foreach (['09-21', '09-21', '09-28', '09-28', '10-05', '10-05', '10-12', '10-12'] as $day) {
            $this->addResult(tracker: $iceland, at: "2026-{$day} 00:00:00", seconds: 1000);
        }

        // Thursdays: 7 puzzles on four Thursdays (1.75 a Thursday, fewer than the Mondays' 2.00)
        foreach (['09-17', '09-17', '09-24', '09-24', '10-01', '10-01', '10-08'] as $day) {
            $this->addResult(tracker: $iceland, at: "2026-{$day} 00:00:00", seconds: 1000);
        }

        // Today is not over: it is in no weekday's average
        for ($i = 0; $i < 5; $i++) {
            $this->addResult(tracker: $iceland, at: '2026-10-14 00:00:00', seconds: 1000);
        }

        $this->recalculate();

        $row = $this->row('is', 'month');
        self::assertSame(1, $row['busiest_weekday']);
        self::assertSame('2.00', $row['busiest_puzzles']);
        self::assertNull($row['busiest_day']);
    }

    public function testAResultKnownToItsMonthOnlyIsInNoBusiestWeekday(): void
    {
        $iceland = $this->player('is');

        foreach (['06', '06', '13', '13', '20'] as $day) {
            $this->addResult(tracker: $iceland, at: "2026-09-{$day} 00:00:00", seconds: 1000);
        }

        // An import known to September only stands on Tuesday 1 September
        for ($i = 0; $i < 10; $i++) {
            $this->addResult(tracker: $iceland, at: '2026-09-01 00:00:00', seconds: 1000, precision: 'month');
        }

        $this->recalculate();

        $row = $this->row('is', 'last_month');
        self::assertSame(15, $row['puzzles'], 'it still counts in last month\'s puzzles');
        self::assertSame(7, $row['busiest_weekday']);
        self::assertSame('1.25', $row['busiest_puzzles']);
    }

    public function testBusiestWeekdayOfAMonthIsByAveragePerOccurrence(): void
    {
        $iceland = $this->player('is');

        // Six puzzles on Wednesdays (September has five of them: 1.2 a Wednesday)
        foreach (['02', '09', '16', '23', '30', '30'] as $day) {
            $this->addResult(tracker: $iceland, at: "2026-09-{$day} 12:00:00", seconds: 1000);
        }

        // Five on Sundays (four of them: 1.25 a Sunday) - fewer puzzles, the busier day
        foreach (['06', '06', '13', '13', '20'] as $day) {
            $this->addResult(tracker: $iceland, at: "2026-09-{$day} 12:00:00", seconds: 1000);
        }

        $this->recalculate();

        $row = $this->row('is', 'last_month');
        self::assertSame(7, $row['busiest_weekday']);
        self::assertSame('1.25', $row['busiest_puzzles']);
        self::assertNull($row['busiest_day']);
        self::assertNull($this->row('is', 'all_time')['busiest_weekday'], 'All time has no busiest day');
    }

    public function testFavouritePieceCountAndCountryRank(): void
    {
        $iceland = $this->player('is');
        $portugal = $this->player('pt');

        $this->addResult(tracker: $iceland, at: '2026-10-12 10:00:00', seconds: 1000, puzzle: PuzzleFixture::PUZZLE_1000_01);
        $this->addResult(tracker: $iceland, at: '2026-10-12 11:00:00', seconds: 1000, puzzle: PuzzleFixture::PUZZLE_1000_02);
        $this->addResult(tracker: $iceland, at: '2026-10-12 12:00:00', seconds: 1000);
        $this->addResult(tracker: $portugal, at: '2026-10-12 12:00:00', seconds: 1000);

        $this->recalculate();

        $iceland = $this->row('is', 'week');
        self::assertSame(1000, $iceland['favourite_pieces']);
        self::assertSame(2, $iceland['favourite_pieces_puzzles']);

        $portugal = $this->row('pt', 'week');
        self::assertNotNull($iceland['country_rank']);
        self::assertNotNull($portugal['country_rank']);
        self::assertLessThan($portugal['country_rank'], $iceland['country_rank']);
        self::assertNull($this->row('world', 'week')['country_rank']);
        self::assertNull($this->row('is', 'week')['countries'], 'Countries puzzling is the world\'s');
    }

    public function testNewPuzzlersAreAccountsRegisteredInThePeriod(): void
    {
        $this->player('is', registeredAt: '2026-10-10 10:00:00', withAccount: true);
        $this->player('is', registeredAt: '2026-09-20 10:00:00', withAccount: true);
        // A name typed in for a pair, no account
        $this->player('is', registeredAt: '2026-10-10 10:00:00', withAccount: false);

        $this->recalculate();

        self::assertSame(1, $this->row('is', 'week')['new_puzzlers']);
        self::assertSame(2, $this->row('is', 'month')['new_puzzlers']);
        self::assertSame(1, $this->row('is', 'last_month')['new_puzzlers']);
        self::assertSame(2, $this->row('is', 'all_time')['new_puzzlers']);
    }

    public function testEveryRowIsRewrittenAndAGoneScopeDeleted(): void
    {
        $this->database->executeStatement(
            "INSERT INTO community_period_stats (scope, period, period_end, puzzles, pieces, seconds, puzzlers, new_puzzlers, computed_at)
             VALUES ('zz', 'week', '2026-01-01', 1, 1, 1, 1, 1, '2026-01-01')",
        );

        $this->recalculate();

        self::assertFalse($this->database->fetchOne("SELECT 1 FROM community_period_stats WHERE scope = 'zz'"));
        self::assertSame(
            0,
            self::int($this->database->fetchOne('SELECT COUNT(*) FROM community_period_stats WHERE computed_at <> :now', ['now' => TestClock::FROZEN_NOW])),
        );
        self::assertSame(4, self::int($this->database->fetchOne("SELECT COUNT(*) FROM community_period_stats WHERE scope = 'world'")));
    }

    public function testMostActiveColumnsPerPeriodAndKind(): void
    {
        $player = $this->player('is');
        $partner = $this->player('is');

        // Week: 1 solo (500) + 1 pair (1000); 8-30 days ago: 1 solo (500); September: 2 solo (500) + 1 pair (500);
        // earlier this year: 1 pair (1000)
        $this->addResult(tracker: $player, at: '2026-10-12 10:00:00', seconds: 1000);
        $this->addResult(tracker: $partner, at: '2026-10-13 10:00:00', seconds: 1000, type: 'duo', members: [$partner, $player], puzzle: PuzzleFixture::PUZZLE_1000_01);
        $this->addResult(tracker: $player, at: '2026-10-01 10:00:00', seconds: 1000);
        $this->addResult(tracker: $player, at: '2026-09-05 10:00:00', seconds: 1000);
        $this->addResult(tracker: $player, at: '2026-09-06 10:00:00', seconds: 1000);
        $this->addResult(tracker: $partner, at: '2026-09-07 10:00:00', seconds: 1000, type: 'duo', members: [$partner, $player]);
        $this->addResult(tracker: $partner, at: '2026-03-07 10:00:00', seconds: 1000, type: 'duo', members: [$partner, $player], puzzle: PuzzleFixture::PUZZLE_1000_02);

        $this->recalculate();

        $row = $this->database->fetchAssociative('SELECT * FROM community_player_stats WHERE player_id = ?', [$player]);
        self::assertIsArray($row);

        $expected = [
            'solves7d' => 2, 'pieces7d' => 1500, 'solo_solves7d' => 1, 'solo_pieces7d' => 500,
            'solves30d' => 3, 'pieces30d' => 2000, 'solo_solves30d' => 2, 'solo_pieces30d' => 1000,
            'solves_last_month' => 3, 'pieces_last_month' => 1500, 'solo_solves_last_month' => 2, 'solo_pieces_last_month' => 1000,
            'solved_total' => 7, 'pieces_total' => 4500, 'solo_solved_total' => 4, 'solo_pieces_total' => 2000,
        ];

        foreach ($expected as $column => $value) {
            self::assertSame($value, self::int($row[$column]), $column);
        }
    }

    private static function int(mixed $value): int
    {
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }

    private function recalculate(): void
    {
        $this->calculator->recalculate(TestClock::now());
    }

    /**
     * @return array{puzzles: int, pieces: int, seconds: int, puzzlers: int, countries: null|int, new_puzzlers: int, busiest_day: null|string, busiest_weekday: null|int, busiest_puzzles: null|string, favourite_pieces: null|int, favourite_pieces_puzzles: null|int, country_rank: null|int, period_start: null|string, period_end: string}
     */
    private function row(string $scope, string $period): array
    {
        $row = $this->database->fetchAssociative(
            'SELECT * FROM community_period_stats WHERE scope = :scope AND period = :period',
            ['scope' => $scope, 'period' => $period],
        );
        self::assertIsArray($row, "{$scope} {$period}");

        $int = static fn (mixed $value): null|int => $value === null ? null : self::int($value);

        return [
            'puzzles' => self::int($row['puzzles']),
            'pieces' => self::int($row['pieces']),
            'seconds' => self::int($row['seconds']),
            'puzzlers' => self::int($row['puzzlers']),
            'countries' => $int($row['countries']),
            'new_puzzlers' => self::int($row['new_puzzlers']),
            'busiest_day' => is_string($row['busiest_day']) ? $row['busiest_day'] : null,
            'busiest_weekday' => $int($row['busiest_weekday']),
            'busiest_puzzles' => is_string($row['busiest_puzzles']) ? $row['busiest_puzzles'] : null,
            'favourite_pieces' => $int($row['favourite_pieces']),
            'favourite_pieces_puzzles' => $int($row['favourite_pieces_puzzles']),
            'country_rank' => $int($row['country_rank']),
            'period_start' => is_string($row['period_start']) ? $row['period_start'] : null,
            'period_end' => is_string($row['period_end']) ? $row['period_end'] : '',
        ];
    }

    /**
     * @return array{prev_puzzles: null|int, prev_pieces: null|int, prev_seconds: null|int, prev_puzzlers: null|int, prev_countries: null|int, prev_new_puzzlers: null|int}
     */
    private function previous(string $scope, string $period): array
    {
        $row = $this->database->fetchAssociative(
            'SELECT prev_puzzles, prev_pieces, prev_seconds, prev_puzzlers, prev_countries, prev_new_puzzlers
             FROM community_period_stats WHERE scope = :scope AND period = :period',
            ['scope' => $scope, 'period' => $period],
        );
        self::assertIsArray($row, "{$scope} {$period}");

        $int = static fn (mixed $value): null|int => $value === null ? null : self::int($value);

        return [
            'prev_puzzles' => $int($row['prev_puzzles']),
            'prev_pieces' => $int($row['prev_pieces']),
            'prev_seconds' => $int($row['prev_seconds']),
            'prev_puzzlers' => $int($row['prev_puzzlers']),
            'prev_countries' => $int($row['prev_countries']),
            'prev_new_puzzlers' => $int($row['prev_new_puzzlers']),
        ];
    }

    private function player(string $country, string $registeredAt = '2025-01-01 00:00:00', bool $withAccount = false): string
    {
        $id = Uuid::uuid7()->toString();

        $this->database->executeStatement(
            'INSERT INTO player (id, code, name, country, is_private, registered_at, user_id) VALUES (:id, :code, :name, :country, false, :registeredAt, :userId)',
            [
                'id' => $id,
                'code' => 'per' . substr(str_replace('-', '', $id), -12),
                'name' => 'Period ' . substr($id, -6),
                'country' => $country,
                'registeredAt' => $registeredAt,
                'userId' => $withAccount ? 'user|' . $id : null,
            ],
        );

        return $id;
    }

    /**
     * @param list<string> $members registered members (the tracker included when they take part)
     * @param list<string> $anonymousMembers names typed in without a player
     * @param bool $withFinishedDay false = an old result with tracked_at only (finished_at NULL)
     */
    private function addResult(
        null|string $tracker,
        string $at,
        null|int $seconds,
        string $type = 'solo',
        array $members = [],
        array $anonymousMembers = [],
        string $puzzle = PuzzleFixture::PUZZLE_500_01,
        bool $suspicious = false,
        null|int $piecesPlaced = null,
        null|int $secondsSpent = null,
        null|string $precision = null,
        bool $withFinishedDay = true,
        // When it was logged, if later than it was finished
        null|string $trackedAt = null,
    ): void {
        $team = null;

        if ($members !== [] || $anonymousMembers !== []) {
            $puzzlers = [];
            foreach ($members as $member) {
                $puzzlers[] = ['player_id' => $member, 'player_name' => null];
            }
            foreach ($anonymousMembers as $name) {
                $puzzlers[] = ['player_id' => null, 'player_name' => $name];
            }
            $team = json_encode(['team_id' => null, 'puzzlers' => $puzzlers], JSON_THROW_ON_ERROR);
        }

        $this->database->executeStatement(
            'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, finished_at_precision, verified, puzzling_type, puzzlers_count, team, suspicious, pieces_placed, seconds_spent)
             VALUES (:id, :player, :puzzle, :seconds, :at, :finishedAt, :precision, false, :type, :count, :team, :suspicious, :piecesPlaced, :secondsSpent)',
            [
                'id' => Uuid::uuid7()->toString(),
                'player' => $tracker,
                'puzzle' => $puzzle,
                'seconds' => $seconds,
                'at' => $trackedAt ?? $at,
                // As production stores it: finished_at is a calendar day at 00:00, tracked_at the moment
                'finishedAt' => $withFinishedDay ? substr($at, 0, 10) . ' 00:00:00' : null,
                'precision' => $precision,
                'type' => $type,
                'count' => max(1, count($members) + count($anonymousMembers)),
                'team' => $team,
                'suspicious' => $suspicious,
                'piecesPlaced' => $piecesPlaced,
                'secondsSpent' => $secondsSpent,
            ],
            ['suspicious' => ParameterType::BOOLEAN],
        );
    }
}
