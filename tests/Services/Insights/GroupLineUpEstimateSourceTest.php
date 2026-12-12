<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Insights;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\FitGroupPredictionModel;
use SpeedPuzzling\Web\Query\GetLineUpEstimateInputs;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\GroupPredictionFitRepository;
use SpeedPuzzling\Web\Services\Insights\GroupLineUpEstimateSource;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupForwardInputs;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupResultSetLoader;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\UserBlockFixture;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\FitsThePredictionModel;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The pair/team forward path on the fixtures (docs/features/puzzle-intelligence/README.md "Pair and team predictions:
 * the forward path"): the daily job stores exactly the replay's end state, the statement reads the live inputs the way
 * the replay does and answers nothing for a line-up the viewer is not in, a blocked member or a missing fit.
 * The fixtures' pair: PLAYER_REGULAR + PLAYER_PRIVATE (TIME_12 on PUZZLE_1000_01, TIME_41 on PUZZLE_1000_03) - the
 * fixtures also have REGULAR blocking PRIVATE, lifted where a test needs the pair's estimates.
 */
final class GroupLineUpEstimateSourceTest extends KernelTestCase
{
    use FitsThePredictionModel;

    private Connection $database;
    private string $teamId;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->database = $container->get(Connection::class);

        /** @var PuzzleIntelligenceRecalculator $recalculator */
        $recalculator = $container->get(PuzzleIntelligenceRecalculator::class);
        $recalculator->recalculate();
        $this->fitPredictionModel();

        /** @var MessageBusInterface $bus */
        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new FitGroupPredictionModel());
        $container->get(EntityManagerInterface::class)->clear();

        $teamId = $this->database->fetchOne('SELECT CAST(puzzling_team_id AS text) FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12]);
        self::assertIsString($teamId);
        $this->teamId = $teamId;
    }

    /**
     * The stored state = GroupPredictionModel::forwardState() of the same results and fit, float for float
     */
    public function testTheDailyJobStoresTheReplaysEndState(): void
    {
        $container = self::getContainer();
        /** @var GroupResultSetLoader $loader */
        $loader = $container->get(GroupResultSetLoader::class);
        /** @var GroupPredictionFitRepository $fits */
        $fits = $container->get(GroupPredictionFitRepository::class);
        $fit = $fits->find(GroupPredictionModel::MODEL_VERSION);
        self::assertNotNull($fit);
        $set = $loader->load(TestClock::now());
        $state = new GroupPredictionModel()->forwardState($set, $fit->parameters());

        $expectedTeams = [];

        foreach ($state->teams as $team => [$weights, $sum, $last, $results]) {
            $expectedTeams[$set->teamIds[$team]] = [$results, $weights, $sum, (int) round($last)];
        }

        $storedTeams = [];

        foreach ($this->database->fetchAllAssociative('SELECT CAST(team_id AS text) AS team_id, results, weight_sum, residual_sum, EXTRACT(EPOCH FROM last_solved_at) AS last FROM group_prediction_team_state WHERE model_version = :v', ['v' => GroupPredictionModel::MODEL_VERSION]) as $row) {
            self::assertIsString($row['team_id']);
            self::assertIsNumeric($row['results']);
            self::assertIsNumeric($row['weight_sum']);
            self::assertIsNumeric($row['residual_sum']);
            self::assertIsNumeric($row['last']);
            $storedTeams[$row['team_id']] = [(int) $row['results'], (float) $row['weight_sum'], (float) $row['residual_sum'], (int) round((float) $row['last'])];
        }

        ksort($expectedTeams);
        ksort($storedTeams);
        self::assertNotSame([], $expectedTeams, 'The fixtures\' pair has results the model predicts');
        self::assertSame($expectedTeams, $storedTeams);
        self::assertArrayHasKey($this->teamId, $storedTeams);

        $expectedMembers = [];

        foreach ($state->members as $player => [$n, $sum, $nKnown, $sumKnown]) {
            $expectedMembers[$set->playerIds[$player]] = [$n, $sum, $nKnown, $sumKnown];
        }

        $storedMembers = [];

        foreach ($this->database->fetchAllAssociative('SELECT CAST(player_id AS text) AS player_id, results, residual_sum, known_results, known_residual_sum FROM group_prediction_member_state WHERE model_version = :v', ['v' => GroupPredictionModel::MODEL_VERSION]) as $row) {
            self::assertIsString($row['player_id']);
            self::assertIsNumeric($row['results']);
            self::assertIsNumeric($row['residual_sum']);
            self::assertIsNumeric($row['known_results']);
            self::assertIsNumeric($row['known_residual_sum']);
            $storedMembers[$row['player_id']] = [(int) $row['results'], (float) $row['residual_sum'], (int) $row['known_results'], (float) $row['known_residual_sum']];
        }

        ksort($expectedMembers);
        ksort($storedMembers);
        self::assertSame($expectedMembers, $storedMembers);
        self::assertArrayHasKey(PlayerFixture::PLAYER_REGULAR, $storedMembers);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM group_prediction_puzzle_state'), 'H3 is off in the shipped fit: no puzzle sums');
    }

    public function testTheStatementReadsTheLiveInputs(): void
    {
        $this->unblock();
        $rows = $this->rows(PlayerFixture::PLAYER_REGULAR, $this->pair(), [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_03, PuzzleFixture::PUZZLE_500_01]);
        self::assertCount(3, $rows);
        $byPuzzle = array_column($rows, null, 'puzzle_id');

        // Solved together: both members know it, the pair's own earlier time is the repeat's anchor
        self::assertSame(2, self::integer($byPuzzle[PuzzleFixture::PUZZLE_1000_01]['knowers']));
        self::assertSame(3600, self::integer($byPuzzle[PuzzleFixture::PUZZLE_1000_01]['own_seconds']));
        self::assertSame(4000, self::integer($byPuzzle[PuzzleFixture::PUZZLE_1000_03]['own_seconds']));
        self::assertNotNull($byPuzzle[PuzzleFixture::PUZZLE_1000_01]['team_results']);
        // The fit and the members' paces once, on the first row only
        self::assertNotNull($rows[0]['fit_parameters']);
        self::assertNotNull($rows[0]['members']);
        self::assertNull($rows[1]['members']);

        // What the forward inputs make of it: the replay's rates (GroupResultSetLoader::rates() on the same pace rows)
        /** @var GroupForwardInputs $inputs */
        $inputs = self::getContainer()->get(GroupForwardInputs::class);
        $built = $inputs->build(PlayerFixture::PLAYER_REGULAR, [$this->pair()], [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_500_01], TestClock::now());
        self::assertNotNull($built);
        $byPuzzle = [];

        foreach ($built[1] as $row) {
            $byPuzzle[$row['puzzleId']] = $row['inputs'];
        }

        self::assertArrayHasKey(PuzzleFixture::PUZZLE_1000_01, $byPuzzle);
        $solved = $byPuzzle[PuzzleFixture::PUZZLE_1000_01];
        self::assertFalse($solved->first);
        self::assertSame(log(3600), $solved->ownEarlier);
        self::assertGreaterThan(0.0, $solved->rate);
        self::assertSame(0, $solved->unknown);
        self::assertGreaterThan(0, $solved->experience);
    }

    public function testNothingForALineUpWithoutTheViewerABlockedMemberOrWithoutAFit(): void
    {
        $puzzles = [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_500_01];

        // The fixtures: REGULAR blocked PRIVATE
        self::assertSame([], $this->rows(PlayerFixture::PLAYER_REGULAR, $this->pair(), $puzzles), 'The viewer blocked a member');
        self::assertSame([], $this->rows(PlayerFixture::PLAYER_PRIVATE, $this->pair(), $puzzles), 'A member blocked the viewer');

        $this->unblock();
        self::assertNotSame([], $this->rows(PlayerFixture::PLAYER_PRIVATE, $this->pair(), $puzzles));
        self::assertSame([], $this->rows(PlayerFixture::PLAYER_ADMIN, $this->pair(), $puzzles), 'The viewer is not in the line-up');

        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_PRIVATE, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );
        self::assertSame([], $this->rows(PlayerFixture::PLAYER_REGULAR, $this->pair(), $puzzles), 'A member blocked the viewer');
        self::assertSame([], $this->rows(PlayerFixture::PLAYER_PRIVATE, $this->pair(), $puzzles), 'The viewer blocked a member');

        // The forward path itself - the test environment aliases the interface to FakeLineUpEstimateSource
        /** @var GroupLineUpEstimateSource $source */
        $source = self::getContainer()->get(GroupLineUpEstimateSource::class);
        /** @var GetPlayerProfile $profiles */
        $profiles = self::getContainer()->get(GetPlayerProfile::class);
        $viewer = $profiles->byId(PlayerFixture::PLAYER_REGULAR);
        self::assertSame([], $source->estimatesFor($viewer, $this->pair(), $puzzles));
        self::assertSame([], $source->estimatesForLineUps($viewer, [$this->pair()], PuzzleFixture::PUZZLE_500_01));

        $this->database->executeStatement('DELETE FROM user_block');
        self::assertNotSame([], $this->rows(PlayerFixture::PLAYER_REGULAR, $this->pair(), $puzzles));
        $this->database->executeStatement('DELETE FROM group_prediction_member_state WHERE model_version = :v', ['v' => GroupPredictionModel::MODEL_VERSION]);
        self::assertSame([], $this->rows(PlayerFixture::PLAYER_REGULAR, $this->pair(), $puzzles), 'A fit without its stored state (before the first run after the deploy): nothing');
        $this->database->executeStatement('DELETE FROM group_prediction_fit WHERE model_version = :v', ['v' => GroupPredictionModel::MODEL_VERSION]);
        self::assertSame([], $this->rows(PlayerFixture::PLAYER_REGULAR, $this->pair(), $puzzles), 'No v2 fit: nothing, never v1');
    }

    /**
     * The chooser's call: several line-ups, one puzzle, one statement - keyed by the line-up's index, a line-up without
     * an answer left out; each estimate's window ordered, its basis from the inputs and its results together the
     * line-up's own printed count - never the model's (its experience at the last fit decides the basis only).
     */
    public function testEstimatesForSeveralLineUpsKeyedByTheirIndex(): void
    {
        $this->database->executeStatement('DELETE FROM user_block');
        // The fixtures' few results fit no windows: give the stored fit some (the source shows nothing without one)
        $this->database->executeStatement(
            "UPDATE group_prediction_fit SET parameters = jsonb_set(jsonb_set(jsonb_set(parameters, '{quantiles}', '{\"all\": [-0.4, -0.15, 0.15, 0.4]}'), '{mean_absolute_z}', '{\"all\": 0.1}'), '{scale_bands}', '[]') WHERE model_version = :v",
            ['v' => GroupPredictionModel::MODEL_VERSION],
        );

        // The forward path itself - the test environment aliases the interface to FakeLineUpEstimateSource
        /** @var GroupLineUpEstimateSource $source */
        $source = self::getContainer()->get(GroupLineUpEstimateSource::class);
        /** @var GetPlayerProfile $profiles */
        $profiles = self::getContainer()->get(GetPlayerProfile::class);
        $viewer = $profiles->byId(PlayerFixture::PLAYER_REGULAR);

        // The pair as ViewerLineUps hands it over: its printed "N together" - here deliberately not the model's count
        $pair = LineUp::create($this->teamId, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE], 0, null, [], resultsTogether: 41);
        $lineUps = [
            $pair,
            LineUp::create(null, [PlayerFixture::PLAYER_REGULAR], 1, null, []),
            LineUp::create(null, [PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN], 0, null, []),
            LineUp::create(null, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES], 0, null, []),
        ];
        $estimates = $source->estimatesForLineUps($viewer, $lineUps, PuzzleFixture::PUZZLE_1000_01);

        self::assertSame([0, 1, 3], array_keys($estimates), 'The line-up without the viewer has no answer, the others keep their index');

        foreach ($estimates as $estimate) {
            self::assertSame(PuzzleFixture::PUZZLE_1000_01, $estimate->puzzleId);
            self::assertGreaterThan(0, $estimate->range80Low);
            self::assertLessThanOrEqual($estimate->range50Low, $estimate->range80Low);
            self::assertLessThanOrEqual($estimate->predictedSeconds, $estimate->range50Low);
            self::assertLessThanOrEqual($estimate->range50High, $estimate->predictedSeconds);
            self::assertLessThanOrEqual($estimate->range80High, $estimate->range50High);
            self::assertLessThan($estimate->range80High, $estimate->range80Low);
        }

        $together = $this->number("SELECT results FROM group_prediction_team_state WHERE model_version = " . GroupPredictionModel::MODEL_VERSION . " AND team_id = '{$this->teamId}'");
        self::assertGreaterThan(0, $together);
        self::assertSame(LineUpEstimateBasis::OwnTime, $estimates[0]->basis, 'The pair solved PUZZLE_1000_01 together (TIME_12)');
        self::assertNotSame(41, $together);
        self::assertSame(41, $estimates[0]->resultsTogether, 'The line-up\'s own count, never the model\'s experience');
        self::assertSame(LineUpEstimateBasis::Members, $estimates[1]->basis, 'A player with a guest has no results together');
        self::assertSame(0, $estimates[1]->resultsTogether);
        self::assertSame(LineUpEstimateBasis::Members, $estimates[3]->basis);
        self::assertSame(0, $estimates[3]->resultsTogether);

        // The same line-up through estimatesFor(): the same estimate
        self::assertEquals([PuzzleFixture::PUZZLE_1000_01 => $estimates[0]], $source->estimatesFor($viewer, $pair, [PuzzleFixture::PUZZLE_1000_01]));
    }

    private static function integer(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function unblock(): void
    {
        $this->database->executeStatement('DELETE FROM user_block WHERE id = :id', ['id' => UserBlockFixture::BLOCK_REGULAR_BLOCKS_PRIVATE]);
    }

    private function pair(): LineUp
    {
        return LineUp::create($this->teamId, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE], 0, null, []);
    }

    /**
     * @param list<string> $puzzleIds
     * @return list<array<string, mixed>>
     */
    private function rows(string $viewerId, LineUp $lineUp, array $puzzleIds): array
    {
        /** @var GetLineUpEstimateInputs $query */
        $query = self::getContainer()->get(GetLineUpEstimateInputs::class);
        /** @var ClockInterface $clock */
        $clock = self::getContainer()->get(ClockInterface::class);

        return $query->rows($viewerId, [$lineUp], $puzzleIds, $clock->now(), GroupPredictionModel::MODEL_VERSION);
    }

    private function number(string $sql): int
    {
        $value = $this->database->fetchOne($sql);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}
