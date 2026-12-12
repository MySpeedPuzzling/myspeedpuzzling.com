<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\Group;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EditPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\FitGroupPredictionModel;
use SpeedPuzzling\Web\Api\V1\TimePredictionResponse;
use SpeedPuzzling\Web\Query\GetGroupShownPrediction;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetSolvingTimePrediction;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Services\Insights\GroupLineUpEstimateSource;
use SpeedPuzzling\Web\Services\Insights\ViewerLineUps;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupShownPredictor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\UserBlockFixture;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\FitsThePredictionModel;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\PredictorKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The frozen pair/team prediction (docs/features/pair-team-predictions/README.md "Storage of the shown pair/team
 * prediction", step 3): a pair added today stores exactly the estimate the puzzle page showed right before (the forward
 * path of model v2) as its `group_shown` row; the daily run keeps it byte for byte - its PHP fingerprint is the loader's
 * SQL one - and removes it only when what it was made for changed, never because the time dropped out of the model's
 * result set; a back-dated add, a missing v2 fit and a failing statement store nothing and never lose the time.
 *
 * The fixtures' pair: PLAYER_REGULAR + PLAYER_PRIVATE (TIME_12, TIME_41) - REGULAR blocks PRIVATE in the fixtures, lifted
 * here (the forward path answers nothing for a line-up with a block).
 */
final class GroupShownPredictionTest extends KernelTestCase
{
    use FitsThePredictionModel;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_01;

    private Connection $database;
    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->database = $container->get(Connection::class);
        $this->database->executeStatement('DELETE FROM user_block WHERE id = :id', ['id' => UserBlockFixture::BLOCK_REGULAR_BLOCKS_PRIVATE]);

        /** @var PuzzleIntelligenceRecalculator $recalculator */
        $recalculator = $container->get(PuzzleIntelligenceRecalculator::class);
        $recalculator->recalculate();
        $this->fitPredictionModel();

        /** @var MessageBusInterface $messageBus */
        $messageBus = $container->get(MessageBusInterface::class);
        $this->messageBus = $messageBus;
        $this->messageBus->dispatch(new FitGroupPredictionModel());
        // The fixtures' few results fit no windows: give the stored fit some (nothing is shown - nor stored - without one)
        $this->database->executeStatement(
            "UPDATE group_prediction_fit SET parameters = jsonb_set(jsonb_set(jsonb_set(parameters, '{quantiles}', '{\"all\": [-0.4, -0.15, 0.15, 0.4]}'), '{mean_absolute_z}', '{\"all\": 0.1}'), '{scale_bands}', '[]') WHERE model_version = :v",
            ['v' => GroupPredictionModel::MODEL_VERSION],
        );
        $container->get(EntityManagerInterface::class)->clear();
    }

    public function testAPairAddedTodayFreezesTheEstimateThePuzzlePageShowed(): void
    {
        $before = $this->estimateNow();
        self::assertNotNull($before, 'The fixtures\' pair has an estimate for the puzzle - else this test proves nothing');

        $timeId = $this->addPair(TestClock::now()->setTime(0, 0));

        $row = $this->shownRow($timeId);
        self::assertNotNull($row, 'A pair added today gets its shown prediction');
        self::assertSame('live', $row['source']);
        self::assertTrue($row['predictable']);
        self::assertSame(GroupPredictionModel::MODEL_VERSION, self::integer($row['model_version']));
        self::assertSame($before->predictedSeconds, self::integer($row['predicted_seconds']));
        self::assertSame($before->range50Low, self::integer($row['range50_low']));
        self::assertSame($before->range50High, self::integer($row['range50_high']));
        self::assertSame($before->range80Low, self::integer($row['range80_low']));
        self::assertSame($before->range80High, self::integer($row['range80_high']));
        self::assertSame($before->basis->value, $row['basis']);
        self::assertSame($before->resultsTogether, self::integer($row['results_together']));
        self::assertIsString($row['window_bucket']);
        self::assertSame($this->fingerprintOf($timeId), $row['fingerprint']);

        // Read back as what the recap shows: the same estimate, the gate applied the same way
        $read = $this->read($timeId);
        self::assertNotNull($read);
        self::assertSame($before->predictedSeconds, $read->predictedSeconds);
        self::assertSame($before->rough, $read->rough);

        // The solo columns stay "not evaluated" - they carry solo model versions only
        self::assertNull($this->database->fetchOne('SELECT predictable FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
    }

    /**
     * One "together" count (docs/features/pair-team-predictions/README.md): the frozen row stores the line-up's printed
     * count at the add - completed results not waiting for verification, this one not yet among them - so the recap
     * says what the puzzle page said, never the model's count at its last fit
     */
    public function testTheFrozenRowStoresTheLineUpsTogetherCountNotTheModels(): void
    {
        $experience = $this->database->fetchOne(
            'SELECT results FROM group_prediction_team_state WHERE model_version = :v AND team_id = (SELECT puzzling_team_id FROM puzzle_solving_time WHERE id = :id)',
            ['v' => GroupPredictionModel::MODEL_VERSION, 'id' => PuzzleSolvingTimeFixture::TIME_12],
        );
        self::assertSame(2, self::integer($experience), 'The model counted both fixture results at its fit');
        // After the fit, one of the two turns out to need verification: the pages say 1 together
        $this->database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_41]);

        $before = $this->estimateNow(PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($before);
        self::assertSame(1, $before->resultsTogether, 'The puzzle page: the line-up\'s count');

        $timeId = $this->addPair(TestClock::now()->setTime(0, 0), PuzzleFixture::PUZZLE_500_01);

        $row = $this->shownRow($timeId);
        self::assertNotNull($row);
        self::assertSame(1, self::integer($row['results_together']), 'Stored as the page showed it, before this result');
        self::assertSame(1, $this->read($timeId, PuzzleFixture::PUZZLE_500_01)?->resultsTogether);
    }

    /**
     * The common case in production: a pair on a puzzle it never solved together - a first try or a repeat by what the
     * members know, never "own time"; frozen = the page's estimate, the gate read back the same way
     */
    public function testAPairOnAPuzzleItNeverSolvedTogetherFreezesThePagesEstimate(): void
    {
        $before = $this->estimateNow(PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($before, 'The pair has an estimate for a puzzle it never solved together');
        self::assertNotSame(LineUpEstimateBasis::OwnTime, $before->basis);

        $timeId = $this->addPair(TestClock::now()->setTime(0, 0), PuzzleFixture::PUZZLE_500_01);

        $read = $this->read($timeId, PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($read);
        self::assertEquals($before, $read, 'The recap and the API read exactly what the puzzle page showed');
    }

    /**
     * The gate verdict after step 1: a puzzle without any difficulty is a rough estimate - stored all the same, read
     * back rough, so neither the recap nor the API shows a "likely" window
     */
    public function testAPuzzleWithoutAnyDifficultyIsStoredAndReadAsRough(): void
    {
        $this->database->executeStatement('DELETE FROM puzzle_difficulty WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_500_01]);
        $this->database->executeStatement('DELETE FROM puzzle_difficulty_estimate WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_500_01]);
        $before = $this->estimateNow(PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($before);
        self::assertTrue($before->rough, 'The puzzle page shows it rough');

        $timeId = $this->addPair(TestClock::now()->setTime(0, 0), PuzzleFixture::PUZZLE_500_01);

        $row = $this->shownRow($timeId);
        self::assertNotNull($row, 'A rough estimate is stored too');
        self::assertNull($row['difficulty_source']);
        $read = $this->read($timeId, PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($read);
        self::assertTrue($read->rough);
        self::assertEquals($before, $read);

        $api = TimePredictionResponse::fromLineUpEstimate($read);
        self::assertSame($read->predictedSeconds, $api->predictedSeconds);
        self::assertNull($api->rangeLowSeconds);
        self::assertNull($api->rangeHighSeconds);
        self::assertNull($api->range80LowSeconds);
        self::assertNull($api->range80HighSeconds);
    }

    public function testTheDailyRunKeepsAnUnchangedOneByteForByte(): void
    {
        $timeId = $this->addPair(TestClock::now()->setTime(0, 0));
        $stored = $this->shownRow($timeId);
        self::assertNotNull($stored);

        $this->messageBus->dispatch(new FitGroupPredictionModel());

        self::assertSame($stored, $this->shownRow($timeId), 'Frozen: the daily run neither rewrites nor removes it');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function changesUnderTheTime(): iterable
    {
        yield 'first try flag' => ['UPDATE puzzle_solving_time SET first_attempt = NOT first_attempt WHERE id = :id', false];
        yield 'unboxed' => ['UPDATE puzzle_solving_time SET unboxed = true WHERE id = :id', false];
        yield 'another day' => ["UPDATE puzzle_solving_time SET finished_at = finished_at - INTERVAL '1 day' WHERE id = :id", false];
        yield 'another puzzle (a merge)' => ["UPDATE puzzle_solving_time SET puzzle_id = '" . PuzzleFixture::PUZZLE_500_02 . "' WHERE id = :id", false];
        yield 'the puzzle made secret' => ["UPDATE puzzle SET hide_until = TIMESTAMP '2030-01-01 00:00:00' WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id)", false];
        yield 'became solo' => ["UPDATE puzzle_solving_time SET puzzling_type = 'solo', team = NULL, puzzling_team_id = NULL, puzzlers_count = 1 WHERE id = :id", false];
        // Out of the model's result set, yet what it was made for is unchanged - it stays
        yield 'marked for verification' => ['UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', true];
        yield 'a comment' => ["UPDATE puzzle_solving_time SET comment = 'great fun' WHERE id = :id", true];
    }

    #[DataProvider('changesUnderTheTime')]
    public function testTheDailyRunRemovesItOnlyWhenWhatItWasMadeForChanged(string $change, bool $kept): void
    {
        $timeId = $this->addPair(TestClock::now()->setTime(0, 0));
        self::assertNotNull($this->shownRow($timeId));

        $this->database->executeStatement($change, ['id' => $timeId]);
        $this->messageBus->dispatch(new FitGroupPredictionModel());

        if ($kept) {
            self::assertNotNull($this->shownRow($timeId));
        } else {
            self::assertNull($this->shownRow($timeId), 'Removed - never recomputed');
        }
    }

    public function testAnEditRemovesItOnlyWhenWhatItWasMadeForChanged(): void
    {
        $timeId = $this->addPair(TestClock::now()->setTime(0, 0));

        $this->edit($timeId, TestClock::now()->setTime(0, 0), comment: 'still the same solve');
        self::assertNotNull($this->shownRow($timeId), 'A comment changes nothing it was made for');

        $this->edit($timeId, TestClock::now()->setTime(0, 0)->modify('-1 day'), comment: 'another day');
        self::assertNull($this->shownRow($timeId), 'Another day: removed, not made again');
    }

    public function testAnEditChangingTheLineUpRemovesIt(): void
    {
        $timeId = $this->addPair(TestClock::now()->setTime(0, 0));
        self::assertNotNull($this->shownRow($timeId));

        $this->edit($timeId, TestClock::now()->setTime(0, 0), comment: null, groupPlayers: ['#player2', 'Guest Puzzler']);

        self::assertNull($this->shownRow($timeId), 'Another line-up (a team of three now)');
    }

    public function testABackDatedPairGetsNone(): void
    {
        $timeId = $this->addPair(TestClock::now()->setTime(0, 0)->modify('-10 days'));

        self::assertNotFalse($this->database->fetchOne('SELECT id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
        self::assertNull($this->shownRow($timeId), 'No verdict for a solve added days later');
    }

    public function testWithoutAV2FitTheTimeIsSavedWithoutAPrediction(): void
    {
        $this->database->executeStatement('DELETE FROM group_prediction_fit WHERE model_version = :v', ['v' => GroupPredictionModel::MODEL_VERSION]);

        $timeId = $this->addPair(TestClock::now()->setTime(0, 0));

        self::assertNotFalse($this->database->fetchOne('SELECT id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
        self::assertNull($this->shownRow($timeId), 'Never v1 in its place');

        /** @var GetSolvingTimePrediction $solo */
        $solo = self::getContainer()->get(GetSolvingTimePrediction::class);
        self::assertNull($solo->resultForTime($timeId), 'Never a solo number for a pair either (the fallback reads solo times only)');
    }

    /**
     * The add form must never break: the forward statement failing inside the handler's transaction (here: its state
     * table gone) costs the prediction only
     */
    public function testAFailingStatementNeverLosesTheTime(): void
    {
        $this->database->executeStatement('ALTER TABLE group_prediction_member_state RENAME TO group_prediction_member_state_gone');

        $timeId = $this->addPair(TestClock::now()->setTime(0, 0));

        self::assertNotFalse($this->database->fetchOne('SELECT id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]), 'The time is saved');
        self::assertNull($this->shownRow($timeId));
    }

    public function testASoloTimeGetsNone(): void
    {
        $timeId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: self::PUZZLE,
            competitionId: null,
            time: '00:30:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: TestClock::now()->setTime(0, 0),
            firstAttempt: false,
            unboxed: false,
        ));

        self::assertNull($this->shownRow($timeId->toString()));
    }

    private function addPair(DateTimeImmutable $finishedAt, string $puzzleId = self::PUZZLE): string
    {
        $timeId = Uuid::uuid7();

        $this->messageBus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: $puzzleId,
            competitionId: null,
            time: '00:31:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: ['#player2'],
            finishedAt: $finishedAt,
            firstAttempt: false,
            unboxed: false,
        ));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $timeId->toString();
    }

    /**
     * @param list<string> $groupPlayers
     */
    private function edit(string $timeId, DateTimeImmutable $finishedAt, null|string $comment, array $groupPlayers = ['#player2']): void
    {
        $this->messageBus->dispatch(new EditPuzzleSolvingTime(
            currentUserId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleSolvingTimeId: $timeId,
            competitionId: null,
            time: '00:31:00',
            comment: $comment,
            groupPlayers: $groupPlayers,
            finishedAt: $finishedAt,
            finishedPuzzlesPhoto: null,
            firstAttempt: false,
            unboxed: false,
            puzzleId: self::PUZZLE,
        ));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function estimateNow(string $puzzleId = self::PUZZLE): null|LineUpEstimate
    {
        $container = self::getContainer();
        /** @var GetPlayerProfile $profiles */
        $profiles = $container->get(GetPlayerProfile::class);
        // The real forward path - the interface is the UI's test fake (FakeLineUpEstimateSource) in the test container
        /** @var GroupLineUpEstimateSource $source */
        $source = $container->get(GroupLineUpEstimateSource::class);
        $teamId = $this->database->fetchOne('SELECT CAST(puzzling_team_id AS text) FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12]);
        self::assertIsString($teamId);
        $viewer = $profiles->byId(PlayerFixture::PLAYER_REGULAR);
        // The pair as the puzzle page has it - its printed "N together" included (ViewerLineUps)
        /** @var ViewerLineUps $viewerLineUps */
        $viewerLineUps = $container->get(ViewerLineUps::class);
        $viewerLineUps->reset();
        $pair = array_values(array_filter($viewerLineUps->forViewer($viewer)->lineUps, static fn (LineUp $lineUp): bool => $lineUp->teamId === $teamId))[0] ?? null;
        self::assertNotNull($pair, 'The fixtures\' pair is one of the viewer\'s line-ups');

        return $source->estimatesFor($viewer, $pair, [$puzzleId])[$puzzleId] ?? null;
    }

    private function fingerprintOf(string $timeId): null|string
    {
        /** @var PuzzleSolvingTimeRepository $times */
        $times = self::getContainer()->get(PuzzleSolvingTimeRepository::class);

        return GroupShownPredictor::fingerprintOf($times->get($timeId));
    }

    private function read(string $timeId, string $puzzleId = self::PUZZLE): null|LineUpEstimate
    {
        /** @var GetGroupShownPrediction $query */
        $query = self::getContainer()->get(GetGroupShownPrediction::class);

        return $query->ofTime($timeId, $puzzleId);
    }

    /**
     * @return null|array<string, mixed>
     */
    private function shownRow(string $timeId): null|array
    {
        $row = $this->database->fetchAssociative(
            'SELECT id, source, predictable, model_version, method, predicted_seconds, range50_low, range50_high, range80_low, range80_high,
                difficulty_used, difficulty_source, k_indices, prior_log, window_bucket, rough, basis, results_together, fingerprint, computed_at
            FROM solving_time_prediction WHERE time_id = :id AND predictor = :predictor',
            ['id' => $timeId, 'predictor' => PredictorKind::GroupShown->value],
        );

        return $row === false ? null : $row;
    }

    private static function integer(mixed $value): int
    {
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}
