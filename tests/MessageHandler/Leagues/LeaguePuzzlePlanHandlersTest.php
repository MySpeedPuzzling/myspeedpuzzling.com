<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\AddLeaguePlanPuzzlesToNights;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\MergeLeagueEntrants;
use SpeedPuzzling\Web\Message\PlanLeaguePuzzles;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SetLeaguePlannedPuzzles;
use SpeedPuzzling\Web\Message\SetLeaguePuzzleSets;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanCell;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanIssue;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanTeam;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanReader;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan\PuzzlePlanSeason;
use SpeedPuzzling\Web\Value\League\LeaguePlannedPuzzleChoice;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanCellState;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanProblemKind;
use SpeedPuzzling\Web\Value\League\LeaguePuzzleSetEntry;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Component\Clock\MockClock;

/**
 * The puzzle plan end to end through its messages and LeaguePuzzlePlanReader (docs/features/leagues/puzzle-plan.md). The
 * algorithm itself: LeaguePuzzlePlannerTest.
 */
final class LeaguePuzzlePlanHandlersTest extends LeagueHandlerTestCase
{
    private const array PUZZLES = [
        PuzzleFixture::PUZZLE_500_01,
        PuzzleFixture::PUZZLE_500_02,
        PuzzleFixture::PUZZLE_500_03,
        PuzzleFixture::PUZZLE_500_04,
        PuzzleFixture::PUZZLE_500_05,
        PuzzleFixture::PUZZLE_300,
    ];

    public function testEighteenTeamsSixWeeksSixPuzzlesThreeCopies(): void
    {
        // The puzzles are on the first night only, and nobody chose the copies: three of each are proposed
        $season = $this->season(self::teams(18), onEveryNight: false);
        $proposed = $this->plan($season);

        self::assertTrue($proposed->wholeLeague);
        self::assertFalse($proposed->setsSaved);
        self::assertSame([3, 3, 3, 3, 3, 3], array_values(array_map(static fn ($puzzle): int => $puzzle->copies, $proposed->sets['']->puzzles)));

        $this->setCopies($season, 3);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $plan = $this->plan($season);

        self::assertSame(0, $plan->openCells());
        self::assertSame([], $plan->issues);

        foreach ($plan->teams as $team) {
            self::assertCount(6, array_unique(self::puzzlesOf($team)), $team->name);
        }

        foreach ($plan->nights as $night) {
            foreach (array_keys($plan->sets['']->puzzles) as $puzzleId) {
                self::assertSame(3, $plan->used($night, '', $puzzleId));
            }
        }

        // Five nights hold none of them yet
        self::assertCount(5, $plan->nightsToPrepare);
        self::assertArrayNotHasKey($season->rounds['Monday'][1], $plan->nightsToPrepare);
    }

    public function testShuffleKeepsWhatWasPickedByHandAndFillChangesNothingElse(): void
    {
        $season = $this->season(self::teams(6));
        $this->setCopies($season, 1);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $before = self::grid($this->plan($season));

        // A conflict is the organiser's decision: saved, shown, counted
        $round = $season->rounds['Monday'][2];
        $pick = $before['Team 01'][1];
        $this->messageBus->dispatch(new SetLeaguePlannedPuzzles($season->leagueId, [new LeaguePlannedPuzzleChoice($season->teams['Team 01'], $round, $pick)]));
        $plan = $this->plan($season);
        $cell = self::cell($plan, 'Team 01', $season->weeks[2]);

        self::assertSame($pick, $cell->puzzleId);
        self::assertTrue($cell->byHand);
        self::assertSame([LeaguePuzzlePlanProblemKind::Repeat, LeaguePuzzlePlanProblemKind::OverCopies], $cell->conflicts);
        self::assertSame(['repeat', 'over_copies'], self::kinds($plan));
        // The team's other night with it, and the other team with it that night
        self::assertSame(3, $plan->conflictCells());

        // "Fill" keeps every place, the conflict too
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 2));
        self::assertSame(self::grid($plan), self::grid($this->plan($season)));

        // "Shuffle" plans around the hand-picked place
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 3, shuffle: true));
        $shuffled = $this->plan($season);
        self::assertSame($pick, self::cell($shuffled, 'Team 01', $season->weeks[2])->puzzleId);
        self::assertSame([], $shuffled->issues);
        self::assertNotSame(self::grid($plan), self::grid($shuffled));

        // The same seed again: the same plan
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 3, shuffle: true));
        self::assertSame(self::grid($shuffled), self::grid($this->plan($season)));

        // … and emptied, then filled, only that place changes
        $this->messageBus->dispatch(new SetLeaguePlannedPuzzles($season->leagueId, [new LeaguePlannedPuzzleChoice($season->teams['Team 01'], $round, null)]));
        self::assertSame(1, $this->plan($season)->openCells());
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 4));
        self::assertSame(self::grid($shuffled), self::grid($this->plan($season)));
    }

    public function testPlayedNightsAreFactsAndAMissedOneKeepsItsPuzzle(): void
    {
        // Weeks 1 and 2 are over, week 3 is tonight's next one
        $season = $this->season(self::teams(6), firstNight: new DateTimeImmutable('2026-10-05 00:00:00'));
        $this->setCopies($season, 1);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $planned = self::grid($this->plan($season));

        // Week 1: Team 01 played another puzzle than planned, Team 02 did not come, Team 03 has no result though others do
        $other = $planned['Team 02'][1];
        $season->record('Team 01', 1, $other, RoundEntryResult::finished(3000));
        $season->record('Team 02', 1, null, RoundEntryResult::didNotStart());
        $plan = $this->plan($season);

        $played = self::cell($plan, 'Team 01', $season->weeks[1]);
        self::assertSame([LeaguePuzzlePlanCellState::Played, $other], [$played->state, $played->puzzleId]);
        $missed = self::cell($plan, 'Team 02', $season->weeks[1]);
        self::assertSame([LeaguePuzzlePlanCellState::Missed, $other], [$missed->state, $missed->puzzleId]);
        self::assertSame([], $missed->conflicts, 'A make-up has its own evening - the copies of the night do not matter.');
        self::assertSame(LeaguePuzzlePlanCellState::Missed, self::cell($plan, 'Team 03', $season->weeks[1])->state);
        // The second night is over too, but nobody entered a result yet
        self::assertSame(LeaguePuzzlePlanCellState::Waiting, self::cell($plan, 'Team 01', $season->weeks[2])->state);

        // Team 01 has the recorded puzzle planned once more later - shown, and gone with "Shuffle"
        self::assertContains('repeat', self::kinds($plan));
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 5, shuffle: true));
        $shuffled = $this->plan($season);
        self::assertSame($other, self::cell($shuffled, 'Team 01', $season->weeks[1])->puzzleId);
        self::assertSame($other, self::cell($shuffled, 'Team 02', $season->weeks[1])->puzzleId);

        foreach ($shuffled->teams as $team) {
            $tocome = array_filter(self::puzzlesOf($team), static fn (int $week): bool => $week > 2, ARRAY_FILTER_USE_KEY);
            self::assertSame([], array_intersect($tocome, [self::puzzlesOf($team)[1] ?? '', self::puzzlesOf($team)[2] ?? '']), $team->name);
        }

        // A place with a result is not the plan's to change
        $this->assertRefused($season, new LeaguePlannedPuzzleChoice($season->teams['Team 01'], $season->rounds['Monday'][1], $other), 'choices[0]', LeagueInputRefused::ALREADY_PLAYED);
    }

    public function testALateTeamIsFilledInWithoutChangingTheOthers(): void
    {
        $season = $this->season(self::teams(18));
        $this->setCopies($season, 3);
        // One team joins late: it has no place in the plan made before
        $this->connection->executeStatement('UPDATE league_entrant SET removed_at = created_at WHERE id = :id', ['id' => $season->teams['Team 18']]);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $before = self::grid($this->plan($season));
        self::assertArrayNotHasKey('Team 18', $before);

        $this->connection->executeStatement('UPDATE league_entrant SET removed_at = NULL WHERE id = :id', ['id' => $season->teams['Team 18']]);
        $this->clear();
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 2));
        $after = self::grid($this->plan($season));

        self::assertSame($before, array_diff_key($after, ['Team 18' => true]));
        self::assertGreaterThanOrEqual(5, count(array_unique(array_filter($after['Team 18']))));
    }

    public function testTeamsWithoutADivisionAreCounted(): void
    {
        $season = PuzzlePlanSeason::create(self::getContainer()->get('doctrine.orm.entity_manager'), PlayerFixture::PLAYER_WITH_STRIPE, new DateTimeImmutable('2026-10-20 00:00:00'), 2, [
            'Monday' => ['teams' => self::teams(3), 'division' => 'Competitive'],
        ], self::PUZZLES);
        $this->setCopies($season, 3);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        self::assertSame([], self::kinds($this->plan($season)));

        $this->connection->executeStatement('UPDATE league_entrant SET division_id = NULL WHERE id IN (:one, :two)', ['one' => $season->teams['Team 01'], 'two' => $season->teams['Team 02']]);
        $this->clear();
        $plan = $this->plan($season);

        self::assertSame(['no_division'], self::kinds($plan));
        self::assertSame(2, $plan->issues[0]->without);
        self::assertCount(1, $plan->teams);
    }

    /**
     * Two nights of one division in a week without places: the roster import enters every team into both, the plan has one
     * puzzle a week for a team - the second night is named, never just missing.
     */
    public function testASecondNightOfTheWeekIsNamed(): void
    {
        $season = $this->season(self::teams(3), weeks: 2);
        $this->setCopies($season, 3);
        $second = $season->addNight('Monday', 11, [['week' => 1, 'regular' => true]], self::teams(3), self::PUZZLES);
        $this->clear();
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $plan = $this->plan($season);

        self::assertSame(0, $plan->openCells());
        self::assertSame(['second_night'], self::kinds($plan));
        self::assertSame([[$second], 3], [$plan->issues[0]->roundIds, $plan->issues[0]->without]);

        // Each team in the night it plays: both are planned
        foreach (self::teams(3) as $index => $team) {
            $entry = $season->entries[$team][$index === 0 ? 11 : 1];
            $this->connection->executeStatement('DELETE FROM competition_participant_round WHERE team_id = :id', ['id' => $entry]);
            $this->connection->executeStatement('DELETE FROM competition_team WHERE id = :id', ['id' => $entry]);
        }

        $this->clear();
        self::assertNotContains('second_night', self::kinds($this->plan($season)));
        self::assertSame([$season->rounds['Monday'][1], $second, $second], array_map(fn (string $team): string => self::cell($this->plan($season), $team, $season->weeks[1])->roundId, self::teams(3)));
    }

    public function testFillCountsOnlyThePlacesItCanFill(): void
    {
        $season = $this->season(self::teams(4), weeks: 3);
        $this->messageBus->dispatch(new SetLeaguePuzzleSets($season->leagueId, [new LeaguePuzzleSetEntry(null, self::PUZZLES[0], 4), new LeaguePuzzleSetEntry(null, self::PUZZLES[1], 4)]));
        $plan = $this->plan($season);
        self::assertSame([12, 8], [$plan->openCells(), $plan->fillableCells]);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $plan = $this->plan($season);
        self::assertSame([4, 0], [$plan->openCells(), $plan->fillableCells]);
        self::assertSame(['more_nights'], self::kinds($plan));

        // A third puzzle with too few copies: as many places as "Fill" really fills
        $this->messageBus->dispatch(new SetLeaguePuzzleSets($season->leagueId, [new LeaguePuzzleSetEntry(null, self::PUZZLES[0], 4), new LeaguePuzzleSetEntry(null, self::PUZZLES[1], 4), new LeaguePuzzleSetEntry(null, self::PUZZLES[2], 1)]));
        $can = $this->plan($season)->fillableCells;
        self::assertGreaterThan(0, $can);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        self::assertGreaterThanOrEqual($can, 4 - $this->plan($season)->openCells());
    }

    public function testWhatDoesNotFitIsSaid(): void
    {
        $season = $this->season(self::teams(19), weeks: 2);
        $this->setCopies($season, 3);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $plan = $this->plan($season);

        self::assertSame(2, $plan->openCells());
        self::assertSame(['night_short', 'night_short'], self::kinds($plan));
        self::assertSame([19, 18, 1], [$plan->issues[0]->needed, $plan->issues[0]->available, $plan->issues[0]->without]);
        self::assertSame([$season->weeks[1]], $plan->issues[0]->weekIds);

        // Two puzzles for two weeks of one team each are enough - one puzzle for two weeks is not
        $this->messageBus->dispatch(new SetLeaguePuzzleSets($season->leagueId, [new LeaguePuzzleSetEntry(null, self::PUZZLES[0], 19)]));
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 2, shuffle: true));
        $plan = $this->plan($season);
        self::assertSame(['more_nights'], self::kinds($plan));
        self::assertSame([2, 1], [$plan->issues[0]->needed, $plan->issues[0]->available]);
    }

    public function testEveryDivisionHasItsOwnSetAndEveryEveningItsOwnCopies(): void
    {
        $evenings = [
            'Monday' => ['teams' => self::teams(4, 'North '), 'side' => 'North', 'division' => 'Competitive', 'puzzles' => array_slice(self::PUZZLES, 0, 2)],
            'Tuesday' => ['teams' => self::teams(4, 'South '), 'side' => 'South', 'division' => 'Competitive', 'day' => 1, 'puzzles' => array_slice(self::PUZZLES, 0, 2)],
            'Wednesday' => ['teams' => self::teams(2, 'Relaxed '), 'division' => 'Relaxed', 'day' => 2, 'puzzles' => array_slice(self::PUZZLES, 4, 2)],
        ];
        $season = PuzzlePlanSeason::create(self::getContainer()->get('doctrine.orm.entity_manager'), PlayerFixture::PLAYER_WITH_STRIPE, new DateTimeImmutable('2026-10-20 00:00:00'), 2, $evenings, []);
        $proposed = $this->plan($season);
        $competitive = $season->divisions['Competitive'];
        $relaxed = $season->divisions['Relaxed'];

        self::assertFalse($proposed->wholeLeague, 'Different puzzles on the nights of the divisions: a set each.');
        self::assertSame(array_slice(self::PUZZLES, 0, 2), array_keys($proposed->sets[$competitive]->puzzles));
        self::assertSame(array_slice(self::PUZZLES, 4, 2), array_keys($proposed->sets[$relaxed]->puzzles));

        $this->messageBus->dispatch(new SetLeaguePuzzleSets($season->leagueId, [
            new LeaguePuzzleSetEntry($competitive, self::PUZZLES[0], 2),
            new LeaguePuzzleSetEntry($competitive, self::PUZZLES[1], 2),
            new LeaguePuzzleSetEntry($relaxed, self::PUZZLES[4], 1),
            new LeaguePuzzleSetEntry($relaxed, self::PUZZLES[5], 1),
        ]));
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $plan = $this->plan($season);

        // Eight Competitive teams, four copies - enough, because the two evenings use the same copies
        self::assertSame(0, $plan->openCells());
        self::assertSame([], $plan->issues);
        self::assertSame(['North', 'South', ''], array_column($plan->blocks(), 'evening'));

        // Turned into one set for everybody and back: the rows follow, nothing is planned twice
        $this->messageBus->dispatch(new SetLeaguePuzzleSets($season->leagueId, array_map(static fn (string $id): LeaguePuzzleSetEntry => new LeaguePuzzleSetEntry(null, $id, 4), [self::PUZZLES[0], self::PUZZLES[1]])));
        $whole = $this->plan($season);
        self::assertTrue($whole->wholeLeague);
        self::assertSame(['not_in_set', 'not_in_set'], self::kinds($whole), 'Relaxed has puzzles that left the set.');
    }

    /**
     * The wizard's awards night is a last week that never counts and has no night: no column, no place, nothing planned.
     * A practice week never counts either, but it is played - with a puzzle of its own.
     */
    public function testAnAwardsWeekIsNotPlannedAPracticeWeekIs(): void
    {
        $season = $this->season(self::teams(6), weeks: 3);
        $this->connection->executeStatement('UPDATE league_week SET counts = false WHERE id = :practice', ['practice' => $season->weeks[1]]);
        $this->connection->executeStatement(
            "INSERT INTO league_week (id, league_id, position, name, starts_on, counts) SELECT :id, league_id, 4, 'Awards night', starts_on + 7, false FROM league_week WHERE id = :last",
            ['id' => Uuid::uuid7()->toString(), 'last' => $season->weeks[3]],
        );
        $this->setCopies($season, 1);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $plan = $this->plan($season);

        self::assertSame(array_values($season->weeks), array_keys($plan->weeks));
        self::assertSame([], $plan->issues);
        self::assertSame(0, $plan->openCells());
        self::assertSame(18, $this->rows('SELECT COUNT(*) FROM league_planned_puzzle WHERE league_id = :league', ['league' => $season->leagueId]));

        foreach ($plan->teams as $team) {
            self::assertSame(array_values($season->weeks), array_keys($team->cells));
            self::assertCount(3, array_unique(self::puzzlesOf($team)), $team->name);
        }
    }

    public function testPuzzlesAreAddedToTheNightsThatLackThem(): void
    {
        $season = $this->season(self::teams(6), weeks: 3, onEveryNight: false);
        $this->setCopies($season, 1);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $plan = $this->plan($season);
        $nights = array_map(static fn (string $roundId): string => $plan->nights[$roundId]->competitionId, array_combine(array_keys($plan->nightsToPrepare), array_keys($plan->nightsToPrepare)));
        self::assertCount(2, $nights);

        // Nobody else's event
        try {
            $this->messageBus->dispatch(new AddLeaguePlanPuzzlesToNights($season->leagueId, $nights, PlayerFixture::PLAYER_REGULAR));
            self::fail('LeagueAccessDenied expected.');
        } catch (LeagueAccessDenied) {
        }

        $this->messageBus->dispatch(new AddLeaguePlanPuzzlesToNights($season->leagueId, $nights, PlayerFixture::PLAYER_WITH_STRIPE));
        $this->clear();

        self::assertSame([], $this->plan($season)->nightsToPrepare);
        $round = $season->rounds['Monday'][3];
        self::assertSame(self::PUZZLES, $this->connection->fetchFirstColumn('SELECT puzzle_id FROM competition_round_puzzle WHERE round_id = :round ORDER BY position', ['round' => $round]), 'A on the plan is A on the night.');
        self::assertSame(['pick', 1], array_values($this->connection->fetchAssociative('SELECT puzzle_format, puzzles_to_solve FROM competition_round WHERE id = :round', ['round' => $round]) ?: []));

        // Again: nothing to do, nothing changes
        $this->messageBus->dispatch(new AddLeaguePlanPuzzlesToNights($season->leagueId, $nights, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(6, $this->rows('SELECT COUNT(*) FROM competition_round_puzzle WHERE round_id = :round', ['round' => $round]));
    }

    public function testASecretPuzzleIsToldByItsLetterAndNeverAddedToAnotherNight(): void
    {
        $season = $this->season(self::teams(6), weeks: 2, onEveryNight: false);
        $this->connection->executeStatement(
            "UPDATE competition_round_puzzle SET hide_until_round_starts = true, hides_everywhere = true, hide_mode = 'entirely' WHERE round_id = :round AND puzzle_id = :puzzle",
            ['round' => $season->rounds['Monday'][1], 'puzzle' => self::PUZZLES[1]],
        );
        $this->connection->executeStatement("UPDATE puzzle SET hide_until = '2026-10-21', hide_image_until = '2026-10-21' WHERE id = :puzzle", ['puzzle' => self::PUZZLES[1]]);
        $this->setCopies($season, 1);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $plan = $this->plan($season);
        $secret = $plan->sets['']->puzzles[self::PUZZLES[1]];

        self::assertSame(['B', true, null, null, null, null], [$secret->letter, $secret->secret, $secret->name, $secret->image, $secret->pieces, $secret->brand]);
        self::assertNotSame(self::PUZZLES[1], $secret->key);
        self::assertSame(self::PUZZLES[1], $plan->puzzleIdByKey($secret->key));

        $round = $season->rounds['Monday'][2];

        try {
            $this->messageBus->dispatch(new AddLeaguePlanPuzzlesToNights($season->leagueId, [$round => $season->events['Monday']], null));
            self::fail('PuzzleIsStillSecret expected.');
        } catch (PuzzleIsStillSecret) {
            self::assertSame(0, $this->rows('SELECT COUNT(*) FROM competition_round_puzzle WHERE round_id = :round', ['round' => $round]));
        }
    }

    /**
     * Secret on its own night's pages only (a puzzle the site knew already): the site-wide dates say nothing of it.
     */
    #[DataProvider('hideModes')]
    public function testAPuzzleOneNightKeepsSecretIsNeverOpenOnAnother(string $hideMode): void
    {
        $season = $this->season(self::teams(6), weeks: 2, onEveryNight: false);
        $this->connection->executeStatement(
            'UPDATE competition_round_puzzle SET hide_until_round_starts = true, hides_everywhere = false, hide_mode = :mode WHERE round_id = :round AND puzzle_id = :puzzle',
            ['mode' => $hideMode, 'round' => $season->rounds['Monday'][1], 'puzzle' => self::PUZZLES[1]],
        );
        $this->setCopies($season, 1);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $this->clear();
        $round = $season->rounds['Monday'][2];

        try {
            $this->messageBus->dispatch(new AddLeaguePlanPuzzlesToNights($season->leagueId, [$round => $season->events['Monday']], null));
            self::fail('PuzzleIsStillSecret expected.');
        } catch (PuzzleIsStillSecret) {
            self::assertSame(0, $this->rows('SELECT COUNT(*) FROM competition_round_puzzle WHERE round_id = :round', ['round' => $round]));
        }
    }

    /**
     * Week 1 lets the puzzle out ten minutes after its start: a minute earlier the other night refuses it, a minute later
     * it takes it - by the time alone, nobody has to do anything.
     */
    public function testTheOtherNightTakesThePuzzleOnceItIsOut(): void
    {
        /** @var MockClock $clock the test environment's clock (config/services_test.php) */
        $clock = self::getContainer()->get('clock');
        $season = $this->season(self::teams(6), weeks: 2, onEveryNight: false);
        $this->connection->executeStatement(
            "UPDATE competition_round_puzzle SET hide_until_round_starts = true, hides_everywhere = false, hide_mode = 'entirely' WHERE round_id = :round AND puzzle_id = :puzzle",
            ['round' => $season->rounds['Monday'][1], 'puzzle' => self::PUZZLES[1]],
        );
        $this->setCopies($season, 1);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $this->clear();
        $round = $season->rounds['Monday'][2];
        $add = new AddLeaguePlanPuzzlesToNights($season->leagueId, [$round => $season->events['Monday']], null);
        $clock->modify('2026-10-20 00:09:00');

        try {
            $this->messageBus->dispatch($add);
            self::fail('PuzzleIsStillSecret expected.');
        } catch (PuzzleIsStillSecret $secret) {
            self::assertSame([$season->rounds['Monday'][1], '2026-10-20 00:10'], [$secret->keptBy?->roundId, $secret->keptBy?->until?->format('Y-m-d H:i')]);
        }

        $this->clear();
        $clock->modify('2026-10-20 00:11:00');
        $this->messageBus->dispatch($add);
        self::assertSame(6, $this->rows('SELECT COUNT(*) FROM competition_round_puzzle WHERE round_id = :round AND NOT hide_until_round_starts', ['round' => $round]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hideModes(): iterable
    {
        yield 'entirely' => ['entirely'];
        yield 'picture only' => ['image_only'];
    }

    public function testMergedTeamsBringTheirNightsAlong(): void
    {
        $season = $this->season(self::teams(2), weeks: 2);
        $this->messageBus->dispatch(new SetLeaguePlannedPuzzles($season->leagueId, [
            new LeaguePlannedPuzzleChoice($season->teams['Team 01'], $season->rounds['Monday'][1], self::PUZZLES[0]),
            new LeaguePlannedPuzzleChoice($season->teams['Team 02'], $season->rounds['Monday'][1], self::PUZZLES[1]),
            new LeaguePlannedPuzzleChoice($season->teams['Team 02'], $season->rounds['Monday'][2], self::PUZZLES[2]),
        ]));
        $this->clear();
        $this->connection->executeStatement('DELETE FROM competition_participant_round WHERE team_id IN (:one, :two)', ['one' => $season->entries['Team 02'][1], 'two' => $season->entries['Team 02'][2]]);
        $this->messageBus->dispatch(new MergeLeagueEntrants($season->leagueId, $season->teams['Team 02'], $season->teams['Team 01']));
        $this->clear();

        self::assertSame([1 => self::PUZZLES[0], 2 => self::PUZZLES[2]], self::grid($this->plan($season))['Team 01']);
    }

    /**
     * The plan means the surviving puzzle after a merge, and the other one again once the merge is undone.
     */
    public function testAMergedPuzzleStaysInThePlan(): void
    {
        $season = $this->season(self::teams(6));
        $this->setCopies($season, 1);
        $this->messageBus->dispatch(new PlanLeaguePuzzles($season->leagueId, 1));
        $planned = 'SELECT COUNT(*) FROM league_planned_puzzle WHERE league_id = :league AND puzzle_id = :puzzle';
        $inSet = 'SELECT COUNT(*) FROM league_puzzle_set_item WHERE league_id = :league AND puzzle_id = :puzzle';
        $survivor = ['league' => $season->leagueId, 'puzzle' => PuzzleFixture::PUZZLE_1000_01];
        $merged = ['league' => $season->leagueId, 'puzzle' => PuzzleFixture::PUZZLE_500_05];
        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: PuzzleFixture::PUZZLE_1000_01,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: [PuzzleFixture::PUZZLE_500_05],
        ));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_1000_01,
            mergedName: 'Merged Name',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 1000,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
        ));
        $this->clear();

        self::assertSame([6, 1], [$this->rows($planned, $survivor), $this->rows($inSet, $survivor)]);

        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(mergeRequestId: $mergeRequestId, adminId: PlayerFixture::PLAYER_ADMIN, survivorPuzzleId: PuzzleFixture::PUZZLE_1000_01));
        $this->clear();

        self::assertSame([6, 1], [$this->rows($planned, $merged), $this->rows($inSet, $merged)]);
        self::assertSame(0, $this->rows($planned, $survivor));
    }

    public function testRefusalsChangeNothing(): void
    {
        $season = $this->season(self::teams(2), weeks: 1);
        $team = $season->teams['Team 01'];
        $round = $season->rounds['Monday'][1];

        $this->assertRefused($season, new LeaguePlannedPuzzleChoice($round, $round, self::PUZZLES[0]), 'choices[0].entrantId', LeagueInputRefused::UNKNOWN);
        $this->assertRefused($season, new LeaguePlannedPuzzleChoice($team, $team, self::PUZZLES[0]), 'choices[0].roundId', LeagueInputRefused::UNKNOWN);
        $this->assertRefused($season, new LeaguePlannedPuzzleChoice($team, $round, PuzzleFixture::PUZZLE_9000), 'choices[0].puzzleId', LeagueInputRefused::UNKNOWN);

        foreach (
            [
                [[new LeaguePuzzleSetEntry(null, PuzzleFixture::PUZZLE_9000, 1)], 'entries[0].puzzleId', LeagueInputRefused::UNKNOWN],
                [[new LeaguePuzzleSetEntry(null, self::PUZZLES[0], 0)], 'entries[0].copies', LeagueInputRefused::OUT_OF_RANGE],
                [[new LeaguePuzzleSetEntry(null, self::PUZZLES[0], 1), new LeaguePuzzleSetEntry(null, self::PUZZLES[0], 2)], 'entries[1]', LeagueInputRefused::DUPLICATE],
                [[new LeaguePuzzleSetEntry($team, self::PUZZLES[0], 1)], 'entries[0].divisionId', LeagueInputRefused::UNKNOWN],
            ] as [$entries, $field, $reason]
        ) {
            try {
                $this->messageBus->dispatch(new SetLeaguePuzzleSets($season->leagueId, $entries));
                self::fail('LeagueInputRefused expected: ' . $field);
            } catch (LeagueInputRefused $exception) {
                self::assertSame([$field, $reason], [$exception->field, $exception->reason]);
            }
        }

        self::assertSame(0, $this->rows('SELECT (SELECT COUNT(*) FROM league_planned_puzzle) + (SELECT COUNT(*) FROM league_puzzle_set_item)'));
    }

    private function assertRefused(PuzzlePlanSeason $season, LeaguePlannedPuzzleChoice $choice, string $field, string $reason): void
    {
        try {
            $this->messageBus->dispatch(new SetLeaguePlannedPuzzles($season->leagueId, [$choice]));
            self::fail('LeagueInputRefused expected: ' . $field);
        } catch (LeagueInputRefused $exception) {
            self::assertSame([$field, $reason], [$exception->field, $exception->reason]);
        }
    }

    /**
     * @param list<string> $teams
     */
    private function season(array $teams, int $weeks = 6, bool $onEveryNight = true, null|DateTimeImmutable $firstNight = null): PuzzlePlanSeason
    {
        return PuzzlePlanSeason::create(
            self::getContainer()->get('doctrine.orm.entity_manager'),
            PlayerFixture::PLAYER_WITH_STRIPE,
            $firstNight ?? new DateTimeImmutable('2026-10-20 00:00:00'),
            $weeks,
            ['Monday' => ['teams' => $teams]],
            self::PUZZLES,
            $onEveryNight,
        );
    }

    private function setCopies(PuzzlePlanSeason $season, int $copies): void
    {
        $this->messageBus->dispatch(new SetLeaguePuzzleSets($season->leagueId, array_map(static fn (string $id): LeaguePuzzleSetEntry => new LeaguePuzzleSetEntry(null, $id, $copies), self::PUZZLES)));
    }

    private function plan(PuzzlePlanSeason $season): LeaguePuzzlePlan
    {
        return self::getContainer()->get(LeaguePuzzlePlanReader::class)->read($season->leagueId, PlayerFixture::PLAYER_WITH_STRIPE);
    }

    private static function cell(LeaguePuzzlePlan $plan, string $team, string $weekId): LeaguePuzzlePlanCell
    {
        foreach ($plan->teams as $candidate) {
            if ($candidate->name === $team) {
                return $candidate->cells[$weekId];
            }
        }

        self::fail('No such team: ' . $team);
    }

    /**
     * @return array<string, array<int, null|string>> team name => week number => puzzle id
     */
    private static function grid(LeaguePuzzlePlan $plan): array
    {
        $grid = [];

        foreach ($plan->teams as $team) {
            $number = 1;

            foreach (array_keys($plan->weeks) as $weekId) {
                $grid[$team->name][$number++] = ($team->cells[$weekId] ?? null)?->puzzleId;
            }
        }

        return $grid;
    }

    /**
     * @return array<int, string> week number => puzzle id
     */
    private static function puzzlesOf(LeaguePuzzlePlanTeam $team): array
    {
        $puzzles = [];
        $number = 1;

        foreach ($team->cells as $cell) {
            if ($cell->puzzleId !== null) {
                $puzzles[$number] = $cell->puzzleId;
            }

            $number++;
        }

        return $puzzles;
    }

    /**
     * @return list<string>
     */
    private static function kinds(LeaguePuzzlePlan $plan): array
    {
        return array_map(static fn (LeaguePuzzlePlanIssue $issue): string => $issue->kind->value, $plan->issues);
    }

    /**
     * @return list<string>
     */
    private static function teams(int $count, string $prefix = 'Team '): array
    {
        return array_map(static fn (int $number): string => sprintf('%s%02d', $prefix, $number), range(1, $count));
    }
}
