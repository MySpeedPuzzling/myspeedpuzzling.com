<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetYearRecapFacts;
use SpeedPuzzling\Web\Services\Puzzled\RecapFacts;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\Puzzled\MosaicOrder;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Puzzled" facts of a player's year (docs/features/puzzled-2026.md): the canonical filters of
 * .claude/rules/queries.md, team membership, imported results, secret puzzles, the streak opt-out, colours and tiers.
 * 2023 - a year the fixtures have no results in.
 */
final class GetYearRecapFactsTest extends KernelTestCase
{
    private const int YEAR = 2023;

    private Connection $database;
    private GetYearRecapFacts $query;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->query = self::getContainer()->get(GetYearRecapFacts::class);
    }

    public function testAYearWithoutResultsIsTheCommunityTier(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapnone');

        $facts = $this->query->forPlayer($playerId, self::YEAR);

        self::assertSame(RecapFacts::VERSION, $facts['version']);
        self::assertSame('community', $facts['tier']);
        self::assertSame(['solves' => 0], $facts['counts']);
        self::assertArrayNotHasKey('covers', $facts);
        self::assertArrayNotHasKey('months', $facts);
        self::assertArrayNotHasKey('speed', $facts);
        self::assertArrayNotHasKey('habits', $facts);
    }

    public function testTierBoundaries(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recaptiers');
        $expected = [1 => 'single', 2 => 'short', 3 => 'short', 4 => 'short', 5 => 'full', 6 => 'full'];

        foreach ($expected as $solves => $tier) {
            YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, sprintf('2023-03-%02d 10:00:00', $solves));
            $facts = $this->query->forPlayer($playerId, self::YEAR);

            self::assertSame($tier, $facts['tier'], $solves . ' solves');
            self::assertSame($solves >= 5, array_key_exists('habits', $facts), $solves . ' solves');
        }
    }

    public function testAnUnfinishedResultAddsItsPiecesButIsNoSolve(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapunfinished');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-02-01 10:00:00', seconds: 3000);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2023-02-02 10:00:00', seconds: 3600, piecesPlaced: 420);

        $facts = $this->query->forPlayer($playerId, self::YEAR);

        self::assertSame(1, YearRecapSeeding::at($facts, 'counts', 'solves'));
        self::assertSame(500 + 420, YearRecapSeeding::at($facts, 'counts', 'pieces'));
        self::assertSame(3000 + 3600, YearRecapSeeding::at($facts, 'counts', 'seconds'));
        self::assertSame([PuzzleFixture::PUZZLE_500_01], $facts['covers']);
        self::assertSame(['puzzleId' => PuzzleFixture::PUZZLE_500_01, 'pieces' => 500], $facts['biggest']);
        // Still an active day of the calendar
        self::assertSame(2, YearRecapSeeding::at($facts, 'counts', 'activeDays'));
    }

    public function testASuspiciousTimeIsLeftOut(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapsuspicious');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-02-01 10:00:00', seconds: 3000);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2023-02-02 10:00:00', seconds: 600, suspicious: true);

        $facts = $this->query->forPlayer($playerId, self::YEAR);

        self::assertSame(1, YearRecapSeeding::at($facts, 'counts', 'solves'));
        self::assertSame(500, YearRecapSeeding::at($facts, 'counts', 'pieces'));
        self::assertSame(3000, YearRecapSeeding::at($facts, 'speed', 'seconds'));
        self::assertSame(1, YearRecapSeeding::at($facts, 'counts', 'activeDays'));
    }

    public function testATeamResultCountsForEveryRegisteredMember(): void
    {
        $tracker = YearRecapSeeding::player($this->database, 'recaptracker');
        $member = YearRecapSeeding::player($this->database, 'recapmember');
        YearRecapSeeding::result($this->database, $tracker, PuzzleFixture::PUZZLE_1000_01, '2023-05-05 18:00:00', seconds: 5400, team: [$member, null]);
        YearRecapSeeding::result($this->database, $tracker, PuzzleFixture::PUZZLE_1000_02, '2023-05-06 18:00:00', seconds: 5000, team: [$member]);

        $memberFacts = $this->query->forPlayer($member, self::YEAR);
        $trackerFacts = $this->query->forPlayer($tracker, self::YEAR);

        foreach ([$memberFacts, $trackerFacts] as $facts) {
            self::assertSame(2, YearRecapSeeding::at($facts, 'counts', 'solves'));
            self::assertSame(2000, YearRecapSeeding::at($facts, 'counts', 'pieces'));
            self::assertSame(2, YearRecapSeeding::at($facts, 'counts', 'activeDays'));
            self::assertSame(['days' => 2, 'from' => '2023-05-05', 'to' => '2023-05-06'], $facts['streak']);
        }

        // Co-puzzlers: registered people only (the guest has no id), each with the solves shared
        self::assertSame([['playerId' => $tracker, 'solves' => 2]], $memberFacts['coPuzzlers']);
        self::assertSame([['playerId' => $member, 'solves' => 2]], $trackerFacts['coPuzzlers']);
        // Team results are no own solo time
        self::assertArrayNotHasKey('speed', $memberFacts);
    }

    public function testAnImportedResultCountsAsASolveButNeverAsATime(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapimported');
        // A claimed slot of an imported team (no tracker) and a claimed imported solo result
        YearRecapSeeding::result($this->database, null, PuzzleFixture::PUZZLE_1000_01, '2023-06-10 12:00:00', seconds: 4000, team: [$playerId, null], competitionId: CompetitionFixture::COMPETITION_WJPC_2024, createdVia: 'event_import');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-06-11 12:00:00', seconds: 1200, competitionId: CompetitionFixture::COMPETITION_WJPC_2024, createdVia: 'event_import');
        // An imported team nobody has claimed is nobody's
        YearRecapSeeding::result($this->database, null, PuzzleFixture::PUZZLE_1000_02, '2023-06-10 12:00:00', seconds: 3900, team: [null, null], competitionId: CompetitionFixture::COMPETITION_WJPC_2024, createdVia: 'event_import');
        // The player's own tracked 500
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2023-07-01 12:00:00', seconds: 2400);

        $facts = $this->query->forPlayer($playerId, self::YEAR);

        self::assertSame(3, YearRecapSeeding::at($facts, 'counts', 'solves'));
        self::assertSame(2400, YearRecapSeeding::at($facts, 'speed', 'seconds'));
        self::assertSame(PuzzleFixture::PUZZLE_500_02, YearRecapSeeding::at($facts, 'speed', 'puzzleId'));
        // The time puzzled is the player's own clock only: 2400, never the imported 4000 + 1200
        self::assertSame(2400, YearRecapSeeding::at($facts, 'counts', 'seconds'));
        self::assertSame([['competitionId' => CompetitionFixture::COMPETITION_WJPC_2024, 'date' => '2023-06-10', 'precision' => 'day', 'solves' => 2]], $facts['events']);
    }

    public function testAnImportedResultIsNoClockOfTheZenHabit(): void
    {
        // Five untimed own solves and five imported (timed by the organiser): fully zen, the imported ones not counted
        $relaxed = YearRecapSeeding::player($this->database, 'recapzen');
        // Only imported solves: no own clock at all - zen 0, not "never timed"
        $importedOnly = YearRecapSeeding::player($this->database, 'recapzenimported');

        for ($day = 1; $day <= 5; $day++) {
            YearRecapSeeding::result($this->database, $relaxed, PuzzleFixture::PUZZLE_500_01, sprintf('2023-08-%02d 10:00:00', $day), seconds: null);

            foreach ([$relaxed, $importedOnly] as $playerId) {
                YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, sprintf('2023-09-%02d 10:00:00', $day), seconds: $day === 1 ? null : 4000, competitionId: CompetitionFixture::COMPETITION_WJPC_2024, createdVia: 'event_import');
            }
        }

        $relaxedFacts = $this->query->forPlayer($relaxed, self::YEAR);
        self::assertSame(10, YearRecapSeeding::at($relaxedFacts, 'counts', 'solves'));
        self::assertSame(1.0, YearRecapSeeding::at($relaxedFacts, 'habits', 'zen'));
        self::assertArrayNotHasKey('seconds', self::counts($relaxedFacts));

        $importedFacts = $this->query->forPlayer($importedOnly, self::YEAR);
        self::assertSame(5, YearRecapSeeding::at($importedFacts, 'counts', 'solves'));
        self::assertSame(0.0, YearRecapSeeding::at($importedFacts, 'habits', 'zen'));
        self::assertArrayNotHasKey('seconds', self::counts($importedFacts));
    }

    /**
     * The personality slide's "why" (habitCounts): per habit the solves showing it and the solves it is a share of -
     * the same expressions as the habit ratios, so each ratio is exactly count / of
     */
    public function testHabitCountsAreTheNumbersBehindTheHabits(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapwhy');
        $friendId = YearRecapSeeding::player($this->database, 'recapwhyfriend');

        // Saturday: a first try, unboxed, a 1000 at an event
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2023-01-07 10:00:00', firstAttempt: true, unboxed: true, competitionId: CompetitionFixture::COMPETITION_WJPC_2024);
        // Sunday: untimed, in a pair
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-01-08 10:00:00', seconds: null, team: [$friendId]);
        // Wednesday: untimed
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2023-02-01 10:00:00', seconds: null);
        // Wednesday: unboxed
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-03-01 10:00:00', unboxed: true);
        // An imported event result without a time: at an event, a 1000, but no clock habit of the player's (zen's base)
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_02, '2023-03-02 10:00:00', seconds: null, competitionId: CompetitionFixture::COMPETITION_WJPC_2024, createdVia: 'event_import');
        // Known only to its month (its stored day is a Saturday): no day, so out of weekender's base
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_03, '2023-04-01 00:00:00', precision: 'month');

        $facts = $this->query->forPlayer($playerId, self::YEAR);

        self::assertSame(6, YearRecapSeeding::at($facts, 'counts', 'solves'));
        // The Polisher was dropped (2026-12-09): no habit, no count of it any more
        self::assertNull(YearRecapSeeding::at($facts, 'habitCounts', 'perfectionist'));
        self::assertNull(YearRecapSeeding::at($facts, 'habits', 'perfectionist'));
        self::assertSame(['count' => 2, 'of' => 5], YearRecapSeeding::at($facts, 'habitCounts', 'weekender'));
        self::assertSame(['count' => YearRecapSeeding::at($facts, 'counts', 'brands'), 'of' => 6], YearRecapSeeding::at($facts, 'habitCounts', 'explorer'));
        self::assertSame(['count' => 2, 'of' => 6], YearRecapSeeding::at($facts, 'habitCounts', 'event_regular'));
        self::assertSame(['count' => 2, 'of' => 6], YearRecapSeeding::at($facts, 'habitCounts', 'no_peeking'));
        self::assertSame(['count' => 1, 'of' => 6], YearRecapSeeding::at($facts, 'habitCounts', 'team_player'));
        self::assertSame(['count' => 2, 'of' => 5], YearRecapSeeding::at($facts, 'habitCounts', 'zen'));
        self::assertSame(['count' => 4, 'of' => 12], YearRecapSeeding::at($facts, 'habitCounts', 'steady'));
        self::assertSame(['count' => 2, 'of' => 6], YearRecapSeeding::at($facts, 'habitCounts', 'marathoner'));

        // Every share's ratio is its count / of - the reason never disagrees with what it was ranked by
        foreach (['weekender', 'event_regular', 'no_peeking', 'team_player', 'zen', 'marathoner'] as $habit) {
            self::assertSame(
                round(self::int(YearRecapSeeding::at($facts, 'habitCounts', $habit, 'count')) / self::int(YearRecapSeeding::at($facts, 'habitCounts', $habit, 'of')), 6),
                YearRecapSeeding::at($facts, 'habits', $habit),
                $habit,
            );
        }

        self::assertSame(4.0, YearRecapSeeding::at($facts, 'habits', 'steady'));
    }

    public function testAnEventOrATimeKnownOnlyToItsMonthShowsNoDay(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapmonthonly');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-04-01 00:00:00', seconds: 2500, competitionId: CompetitionFixture::COMPETITION_WJPC_2024, precision: 'month');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2023-01-01 00:00:00', seconds: 2100, precision: 'year');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2023-06-15 10:00:00', competitionId: CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024);

        $facts = $this->query->forPlayer($playerId, self::YEAR);

        self::assertSame([
            ['competitionId' => CompetitionFixture::COMPETITION_WJPC_2024, 'date' => '2023-04-01', 'precision' => 'month', 'solves' => 1],
            ['competitionId' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, 'date' => '2023-06-15', 'precision' => 'day', 'solves' => 1],
        ], $facts['events']);
        self::assertSame('2023-01-01', YearRecapSeeding::at($facts, 'speed', 'date'));
        self::assertSame('year', YearRecapSeeding::at($facts, 'speed', 'precision'));
    }

    public function testASecretPuzzleIsLeftOutEverywhere(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapsecret');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-02-01 10:00:00', seconds: 3000);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_9000, '2023-02-03 10:00:00', seconds: 90000);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_03, '2023-02-04 10:00:00', seconds: 1000);
        $this->database->executeStatement("UPDATE puzzle SET hide_until = '2099-01-01' WHERE id IN (:a, :b)", ['a' => PuzzleFixture::PUZZLE_9000, 'b' => PuzzleFixture::PUZZLE_500_03]);

        $facts = $this->query->forPlayer($playerId, self::YEAR);

        self::assertSame(1, YearRecapSeeding::at($facts, 'counts', 'solves'));
        self::assertSame(500, YearRecapSeeding::at($facts, 'counts', 'pieces'));
        self::assertSame([PuzzleFixture::PUZZLE_500_01], $facts['covers']);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, YearRecapSeeding::at($facts, 'biggest', 'puzzleId'));
        self::assertSame(PuzzleFixture::PUZZLE_500_01, YearRecapSeeding::at($facts, 'last', 'puzzleId'));
        self::assertSame(3000, YearRecapSeeding::at($facts, 'speed', 'seconds'));
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_9000, (string) json_encode($facts));
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_03, (string) json_encode($facts));
    }

    public function testTheStreakIsLeftOutForAPlayerWhoTurnedStreaksOff(): void
    {
        $withStreak = YearRecapSeeding::player($this->database, 'recapstreak');
        $optedOut = YearRecapSeeding::player($this->database, 'recapnostreak', streakOptedOut: true);

        foreach ([$withStreak, $optedOut] as $playerId) {
            foreach (['2023-04-01', '2023-04-02', '2023-04-03', '2023-04-10', '2023-04-11'] as $day) {
                YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, $day . ' 10:00:00');
            }
        }

        self::assertSame(['days' => 3, 'from' => '2023-04-01', 'to' => '2023-04-03'], $this->query->forPlayer($withStreak, self::YEAR)['streak']);
        self::assertArrayNotHasKey('streak', $this->query->forPlayer($optedOut, self::YEAR));
    }

    public function testDatesKnownOnlyToTheMonthOrYear(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapprecision');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-01-01 00:00:00', precision: 'year');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2023-03-01 00:00:00', precision: 'month');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2023-05-20 10:00:00');

        $facts = $this->query->forPlayer($playerId, self::YEAR);

        self::assertSame(3, YearRecapSeeding::at($facts, 'counts', 'solves'));
        // The year-only result has no month, the month-only one has no day
        self::assertSame([0, 0, 1, 0, 1, 0, 0, 0, 0, 0, 0, 0], $facts['months']);
        self::assertSame(['puzzleId' => PuzzleFixture::PUZZLE_1000_01, 'date' => '2023-05-20'], $facts['first']);
        self::assertSame(['puzzleId' => PuzzleFixture::PUZZLE_1000_01, 'date' => '2023-05-20'], $facts['last']);
        self::assertSame(1, YearRecapSeeding::at($facts, 'counts', 'activeDays'));
    }

    public function testSpeedIsComparedWithTheOwnEarlierBest(): void
    {
        $improved = YearRecapSeeding::player($this->database, 'recapfaster');
        YearRecapSeeding::result($this->database, $improved, PuzzleFixture::PUZZLE_500_01, '2022-06-01 10:00:00', seconds: 3000);
        YearRecapSeeding::result($this->database, $improved, PuzzleFixture::PUZZLE_500_02, '2023-06-01 10:00:00', seconds: 2800);
        YearRecapSeeding::result($this->database, $improved, PuzzleFixture::PUZZLE_500_03, '2023-07-01 10:00:00', seconds: 2700);

        $notYet = YearRecapSeeding::player($this->database, 'recapnotyet');
        YearRecapSeeding::result($this->database, $notYet, PuzzleFixture::PUZZLE_500_01, '2022-06-01 10:00:00', seconds: 2000);
        YearRecapSeeding::result($this->database, $notYet, PuzzleFixture::PUZZLE_500_02, '2023-06-01 10:00:00', seconds: 2500);

        $speed = $this->query->forPlayer($improved, self::YEAR)['speed'];
        self::assertSame(['pieces' => 500, 'puzzleId' => PuzzleFixture::PUZZLE_500_03, 'seconds' => 2700, 'date' => '2023-07-01', 'precision' => 'day', 'previousBest' => 3000, 'isNewBest' => true], $speed);

        $speed = $this->query->forPlayer($notYet, self::YEAR)['speed'];
        self::assertSame(2500, YearRecapSeeding::at($speed, 'seconds'));
        self::assertSame(2000, YearRecapSeeding::at($speed, 'previousBest'));
        self::assertFalse(YearRecapSeeding::at($speed, 'isNewBest'));
    }

    public function testSpeedOfAPlayerWhoseTimesAllFallInTheYearIsComparedWithTheEarlierTimesOfTheYear(): void
    {
        // Joined this year: nothing before the year, so the fastest is compared with the times of the year before it
        $joined = YearRecapSeeding::player($this->database, 'recapjoined');
        YearRecapSeeding::result($this->database, $joined, PuzzleFixture::PUZZLE_500_01, '2023-01-10 10:00:00', seconds: 3600);
        YearRecapSeeding::result($this->database, $joined, PuzzleFixture::PUZZLE_500_02, '2023-02-10 10:00:00', seconds: 3100);
        YearRecapSeeding::result($this->database, $joined, PuzzleFixture::PUZZLE_500_03, '2023-03-10 10:00:00', seconds: 2900);
        // A slower time after the fastest one is no "best before"
        YearRecapSeeding::result($this->database, $joined, PuzzleFixture::PUZZLE_500_01, '2023-04-10 10:00:00', seconds: 3000);

        $speed = $this->query->forPlayer($joined, self::YEAR)['speed'];
        self::assertSame(['pieces' => 500, 'puzzleId' => PuzzleFixture::PUZZLE_500_03, 'seconds' => 2900, 'date' => '2023-03-10', 'precision' => 'day', 'previousBest' => 3100, 'isNewBest' => true], $speed);

        // An earlier time of the same day counts as before (solve moment, then logging moment)
        $sameDay = YearRecapSeeding::player($this->database, 'recapsameday');
        YearRecapSeeding::result($this->database, $sameDay, PuzzleFixture::PUZZLE_500_01, '2023-05-01 09:00:00', seconds: 3300);
        YearRecapSeeding::result($this->database, $sameDay, PuzzleFixture::PUZZLE_500_02, '2023-05-01 18:00:00', seconds: 3200);

        $speed = $this->query->forPlayer($sameDay, self::YEAR)['speed'];
        self::assertSame(3200, YearRecapSeeding::at($speed, 'seconds'));
        self::assertSame(3300, YearRecapSeeding::at($speed, 'previousBest'));

        // The fastest is the very first 500-piece time: only then there is no best before it
        $firstIsFastest = YearRecapSeeding::player($this->database, 'recapfirstfast');
        YearRecapSeeding::result($this->database, $firstIsFastest, PuzzleFixture::PUZZLE_500_01, '2023-01-10 10:00:00', seconds: 2500);
        YearRecapSeeding::result($this->database, $firstIsFastest, PuzzleFixture::PUZZLE_500_02, '2023-02-10 10:00:00', seconds: 2700);

        $speed = $this->query->forPlayer($firstIsFastest, self::YEAR)['speed'];
        self::assertNull(YearRecapSeeding::at($speed, 'previousBest'));
        self::assertTrue(YearRecapSeeding::at($speed, 'isNewBest'));
    }

    public function testColoursEveryDistinctPuzzleWithItsMeanColourAndChipsFromTheLargestRealColour(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapcolours');
        YearRecapSeeding::colours($this->database, PuzzleFixture::PUZZLE_500_01, [
            ['hex' => '#f0f0f0', 'share' => 0.5, 'family' => 'white'],
            ['hex' => '#2255aa', 'share' => 0.3, 'family' => 'blue'],
            ['hex' => '#aa2222', 'share' => 0.2, 'family' => 'red'],
        ], ['white' => 0.5, 'blue' => 0.3, 'red' => 0.2]);
        YearRecapSeeding::colours($this->database, PuzzleFixture::PUZZLE_500_02, [
            ['hex' => '#cc3311', 'share' => 0.6, 'family' => 'red'],
            ['hex' => '#111111', 'share' => 0.4, 'family' => 'black'],
        ], ['red' => 0.6, 'black' => 0.4]);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2023-03-02 10:00:00');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-03-01 10:00:00');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2023-03-03 10:00:00');
        // No analysis: in the mosaic without a colour (read off its picture when drawn), no chip
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2023-03-04 10:00:00');
        // A picture still secret: not in the mosaic at all
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_02, '2023-03-05 10:00:00');
        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_1000_02]);

        $colours = $this->query->forPlayer($playerId, self::YEAR)['colours'];

        // Distinct puzzles in the order first solved; the hex is the palette's mean (by share, in linear light)
        self::assertSame([
            ['puzzleId' => PuzzleFixture::PUZZLE_500_01, 'hex' => MosaicOrder::dominant([['#f0f0f0', 0.5], ['#2255aa', 0.3], ['#aa2222', 0.2]])],
            ['puzzleId' => PuzzleFixture::PUZZLE_500_02, 'hex' => MosaicOrder::dominant([['#cc3311', 0.6], ['#111111', 0.4]])],
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_01],
        ], YearRecapSeeding::at($colours, 'puzzles'));
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_1000_02, (string) json_encode($colours));
        self::assertSame(['family' => 'red', 'hex' => '#cc3311', 'stripes' => 2], YearRecapSeeding::at($colours, 'chips', 0));
        self::assertSame(['family' => 'blue', 'hex' => '#2255aa', 'stripes' => 1], YearRecapSeeding::at($colours, 'chips', 1));
        self::assertEqualsWithDelta(round((0.2 + 0.6 + 0.6) / 3, 4), YearRecapSeeding::at($colours, 'families', 'red'), 0.0001);
    }

    public function testThemesCountDistinctPuzzlesOfCertainTags(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapthemes');
        YearRecapSeeding::tag($this->database, PuzzleFixture::PUZZLE_500_01, 'holiday.christmas');
        YearRecapSeeding::tag($this->database, PuzzleFixture::PUZZLE_500_02, 'holiday.christmas');
        YearRecapSeeding::tag($this->database, PuzzleFixture::PUZZLE_500_02, 'scene.winter', uncertain: true);
        YearRecapSeeding::tag($this->database, PuzzleFixture::PUZZLE_500_01, 'style.watercolour');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-12-01 10:00:00');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2023-12-02 10:00:00');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2023-12-03 10:00:00');

        self::assertSame([['tag' => 'holiday.christmas', 'puzzles' => 2]], $this->query->forPlayer($playerId, self::YEAR)['themes']);
    }

    private static function int(mixed $value): int
    {
        self::assertIsInt($value);

        return $value;
    }


    /**
     * @param array<string, mixed> $facts
     * @return array<mixed>
     */
    private static function counts(array $facts): array
    {
        $counts = $facts['counts'] ?? null;
        self::assertIsArray($counts);

        return $counts;
    }
}
