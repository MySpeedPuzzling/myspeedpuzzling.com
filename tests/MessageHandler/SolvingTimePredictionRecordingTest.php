<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\BackfillSolvingTimePredictions;
use SpeedPuzzling\Web\Message\EditPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\FitPredictionModel;
use SpeedPuzzling\Web\Query\GetPlayerPrediction;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ReconstructionScopeProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The prediction stored when a time is added or edited (SolvingTimePredictor): live for a solve of
 * today or yesterday, a reconstruction in the same request for back-dated adds, a background reconstruction for edits
 * that made the stored prediction obsolete - and never rewritten otherwise.
 *
 * @phpstan-type PredictionRow array{predictable: null|bool, prediction_method: null|string, predicted_seconds: null|int, predicted_range_low_seconds: null|int, predicted_range_high_seconds: null|int, predicted_attempt_number: null|int, prediction_last_time_seconds: null|int, prediction_source: null|string, prediction_model_version: null|int}
 */
final class SolvingTimePredictionRecordingTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $database;
    private InMemoryTransport $asyncTransport;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->database = $container->get(Connection::class);

        $asyncTransport = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $asyncTransport);
        $this->asyncTransport = $asyncTransport;

        /** @var PuzzleIntelligenceRecalculator $recalculator */
        $recalculator = $container->get(PuzzleIntelligenceRecalculator::class);
        $recalculator->recalculate();
    }

    /**
     * PLAYER_REGULAR solved PUZZLE_500_02 three times: the stored prediction is exactly what the puzzle
     * page showed right before the new solve - not what the recap would compute afterwards.
     */
    public function testAddingATimeOfTodayStoresThePredictionTheSiteShowedBefore(): void
    {
        /** @var GetPlayerPrediction $getPlayerPrediction */
        $getPlayerPrediction = self::getContainer()->get(GetPlayerPrediction::class);
        $shownBefore = $getPlayerPrediction->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($shownBefore);

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:26:40', finishedAt: null);

        $row = $this->predictionRow($timeId);
        self::assertTrue($row['predictable']);
        self::assertSame('live', $row['prediction_source']);
        self::assertSame('personal', $row['prediction_method']);
        self::assertSame($shownBefore->predictedSeconds, $row['predicted_seconds']);
        self::assertSame($shownBefore->rangeLowSeconds, $row['predicted_range_low_seconds']);
        self::assertSame($shownBefore->rangeHighSeconds, $row['predicted_range_high_seconds']);
        self::assertSame(4, $row['predicted_attempt_number']);
        self::assertSame(1700, $row['prediction_last_time_seconds']);
        self::assertSame(TimePredictionCalculator::MODEL_VERSION, $row['prediction_model_version']);
        self::assertSame([], $this->queuedReconstructions());

        // ... and side by side, as the statistical predictor's live row of the current model
        $side = $this->sideRow($timeId);
        self::assertSame('live', $side['source']);
        self::assertTrue($side['predictable']);
        self::assertSame('personal', $side['method']);
        self::assertSame($shownBefore->predictedSeconds, $side['predicted_seconds']);
        self::assertSame($shownBefore->rangeLowSeconds, $side['range50_low']);
        self::assertSame($shownBefore->range80HighSeconds, $side['range80_high']);
        self::assertNotNull($side['window_bucket']);
    }

    /**
     * Nobody solved PUZZLE_HIDDEN_IMAGE (hidden only inside its competition round), its brand has enough indices at
     * 500 pieces: the side-by-side row predicts it from the prior alone, the shown prediction says not predictable.
     */
    public function testAPriorOnlyPredictionIsStoredSideBySideButNotShown(): void
    {
        $this->messageBus->dispatch(new FitPredictionModel());

        $timeId = $this->addSoloTime(CompetitionApiFixture::PUZZLE_HIDDEN_IMAGE, '00:40:00', finishedAt: null);

        self::assertFalse($this->predictionRow($timeId)['predictable']);

        $side = $this->sideRow($timeId);
        self::assertTrue($side['predictable']);
        self::assertSame(0, $side['k_indices']);
        self::assertSame('shrunk', $side['difficulty_source']);
        self::assertNotNull($side['prior_log']);
    }

    public function testAYesterdaySolveIsStillPredictedLive(): void
    {
        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:26:40', finishedAt: $this->now()->modify('-1 day')->setTime(0, 0));

        $row = $this->predictionRow($timeId);
        self::assertTrue($row['predictable']);
        self::assertSame('live', $row['prediction_source']);
    }

    /**
     * PUZZLE_9000 has no difficulty score and nobody solved it before: nothing to predict from.
     */
    public function testAddingATimeWithoutDataStoresNotPredictable(): void
    {
        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_9000, '20:00:00', finishedAt: null);

        $row = $this->predictionRow($timeId);
        self::assertFalse($row['predictable']);
        self::assertSame('live', $row['prediction_source']);
        self::assertNull($row['predicted_seconds']);
        self::assertNull($row['prediction_method']);
    }

    /**
     * The solo columns stay "not evaluated" for a pair/team - its own frozen prediction is a `group_shown` row in
     * solving_time_prediction (GroupShownPredictionTest), never these columns
     */
    public function testAGroupTimeIsNotEvaluated(): void
    {
        $timeId = Uuid::uuid7();

        $this->messageBus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: PuzzleFixture::PUZZLE_500_02,
            competitionId: null,
            time: '00:20:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: ['Guest Puzzler'],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));

        $row = $this->predictionRow($timeId->toString());
        self::assertNull($row['predictable']);
        self::assertNull($row['prediction_source']);
        self::assertSame([], $this->queuedReconstructions());
    }

    /**
     * Solved ten days ago: today's tables already hold everything after that day, so the time is reconstructed (only
     * data before the solve) - in the add's own request, before persist(): stored when the recap reads it, nothing queued.
     * And it is exactly what the backfill's reconstruction of the committed time makes - shown and side by side.
     */
    public function testABackDatedTimeStoresItsReconstructionInTheSameRequest(): void
    {
        $this->messageBus->dispatch(new FitPredictionModel());

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:26:40', finishedAt: $this->now()->modify('-10 days')->setTime(0, 0));

        $row = $this->predictionRow($timeId);
        self::assertTrue($row['predictable']);
        self::assertSame('reconstructed', $row['prediction_source']);
        self::assertSame('personal', $row['prediction_method']);
        self::assertSame([], $this->queuedReconstructions());

        $this->assertEqualsTheReconstructionOfTheSavedTime($timeId);
        $side = $this->sideRow($timeId);
        self::assertSame('reconstructed', $side['source']);
        self::assertSame($row['predicted_seconds'], $side['predicted_seconds']);
    }

    /**
     * A back-dated first try (nobody's attempt of PUZZLE_500_04 before it): the statistical path of the reconstruction,
     * the same as the committed time's reconstruction too - also when it says "not predictable".
     */
    public function testABackDatedFirstTryStoresTheSameAsTheReconstructionOfTheSavedTime(): void
    {
        $this->messageBus->dispatch(new FitPredictionModel());

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_04, '00:40:00', finishedAt: $this->now()->modify('-20 days')->setTime(0, 0));

        self::assertNotNull($this->predictionRow($timeId)['predictable']);
        self::assertSame('reconstructed', $this->predictionRow($timeId)['prediction_source']);
        self::assertSame([], $this->queuedReconstructions());
        $this->assertEqualsTheReconstructionOfTheSavedTime($timeId);
    }

    /**
     * The stored prediction is final: neither the backfill (also asked to recompute every reconstruction) nor a new fit
     * rewrites it - "the same no matter who is looking at it and when" (prediction-history.md).
     */
    public function testABackDatedPredictionSurvivesTheBackfillAndARecompute(): void
    {
        $this->messageBus->dispatch(new FitPredictionModel());
        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:26:40', finishedAt: $this->now()->modify('-10 days')->setTime(0, 0));
        $stored = $this->predictionRowWithComputedAt($timeId);

        // Something the reconstruction reads changes: another earlier solve of the puzzle appears before it
        $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:20:00', finishedAt: $this->now()->modify('-12 days')->setTime(0, 0));
        // A new fit (the frozen clock: at the prediction's own instant - a recompute would take it as older), then the
        // daily backfill and the post-fit recompute
        $this->messageBus->dispatch(new FitPredictionModel());
        $this->messageBus->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR));
        $this->messageBus->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR, recomputeReconstructed: true));

        self::assertSame($stored, $this->predictionRowWithComputedAt($timeId));
    }

    /**
     * A failing read must not cost the player their time - also on the back-dated path: the reconstruction runs in a
     * savepoint, the time is saved unevaluated and handed to the background reconstruction.
     */
    public function testAFailingReconstructionNeverLosesTheTime(): void
    {
        // The reconstruction reads the fits; nothing else in a back-dated add does
        $this->database->executeStatement('ALTER TABLE prediction_model_fit RENAME TO prediction_model_fit_gone');

        try {
            $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_04, '00:40:00', finishedAt: $this->now()->modify('-20 days')->setTime(0, 0));
        } finally {
            $this->database->executeStatement('ALTER TABLE prediction_model_fit_gone RENAME TO prediction_model_fit');
        }

        /** @var int|string|false $seconds */
        $seconds = $this->database->fetchOne('SELECT seconds_to_solve FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertSame(2400, (int) $seconds);
        self::assertNull($this->predictionRow($timeId)['predictable']);
        self::assertSame([PlayerFixture::PLAYER_REGULAR], $this->queuedReconstructions());
    }

    /**
     * A failing read must not cost the player their time: the prediction runs in a savepoint, the time
     * is saved unevaluated and handed to the background reconstruction.
     */
    public function testAFailingPredictionNeverLosesTheTime(): void
    {
        // The personal prediction reads global_improvement_ratio; nothing else in the add does
        $this->database->executeStatement('ALTER TABLE global_improvement_ratio RENAME TO global_improvement_ratio_gone');

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:26:40', finishedAt: null);

        $this->database->executeStatement('ALTER TABLE global_improvement_ratio_gone RENAME TO global_improvement_ratio');

        /** @var int|string|false $seconds */
        $seconds = $this->database->fetchOne('SELECT seconds_to_solve FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertSame(1600, (int) $seconds);
        self::assertNull($this->predictionRow($timeId)['predictable']);
        self::assertSame([PlayerFixture::PLAYER_REGULAR], $this->queuedReconstructions());
    }

    public function testEditingOnlyTheSecondsKeepsThePrediction(): void
    {
        $this->messageBus->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR));
        $before = $this->predictionRow(PuzzleSolvingTimeFixture::TIME_07);
        self::assertNotNull($before['predictable']);

        $this->edit(PuzzleSolvingTimeFixture::TIME_07, time: '00:30:00', finishedAt: $this->finishedAtOf(PuzzleSolvingTimeFixture::TIME_07));

        self::assertSame($before, $this->predictionRow(PuzzleSolvingTimeFixture::TIME_07));
        self::assertSame([], $this->queuedReconstructions());
    }

    public function testMovingTheResultToAnotherPuzzleQueuesAReconstruction(): void
    {
        $this->messageBus->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR));
        self::assertNotNull($this->predictionRow(PuzzleSolvingTimeFixture::TIME_07)['predictable']);

        $this->edit(PuzzleSolvingTimeFixture::TIME_07, time: '00:31:40', finishedAt: $this->finishedAtOf(PuzzleSolvingTimeFixture::TIME_07), puzzleId: PuzzleFixture::PUZZLE_500_04);

        self::assertNull($this->predictionRow(PuzzleSolvingTimeFixture::TIME_07)['predictable']);
        self::assertSame([[PuzzleSolvingTimeFixture::TIME_07]], $this->queuedReevaluations());

        // The worker's turn: a new prediction for the puzzle it really was
        $this->messageBus->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR, [PuzzleSolvingTimeFixture::TIME_07]));
        self::assertSame('reconstructed', $this->predictionRow(PuzzleSolvingTimeFixture::TIME_07)['prediction_source']);
    }

    /**
     * The statistical model (v3 here) does not read whether the solve was unboxed: the stored prediction stays (the
     * candidate's first try does read it - ShownModelV7Test).
     */
    public function testUnboxingKeepsAPredictionThatDidNotReadIt(): void
    {
        $this->messageBus->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR));
        $before = $this->predictionRow(PuzzleSolvingTimeFixture::TIME_07);
        self::assertNotNull($before['predictable']);

        $this->edit(PuzzleSolvingTimeFixture::TIME_07, time: '00:31:40', finishedAt: $this->finishedAtOf(PuzzleSolvingTimeFixture::TIME_07), unboxed: true);

        self::assertSame($before, $this->predictionRow(PuzzleSolvingTimeFixture::TIME_07));
        self::assertSame([], $this->queuedReconstructions());
    }

    public function testMovingTheSolveToAnotherDayQueuesAReconstruction(): void
    {
        $this->messageBus->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR));
        self::assertNotNull($this->predictionRow(PuzzleSolvingTimeFixture::TIME_07)['predictable']);

        $this->edit(PuzzleSolvingTimeFixture::TIME_07, time: '00:31:40', finishedAt: $this->now()->modify('-40 days')->setTime(0, 0));

        self::assertNull($this->predictionRow(PuzzleSolvingTimeFixture::TIME_07)['predictable']);
        self::assertSame([PlayerFixture::PLAYER_REGULAR], $this->queuedReconstructions());
        self::assertSame([[PuzzleSolvingTimeFixture::TIME_07]], $this->queuedReevaluations(), 'named explicitly - see BackfillSolvingTimePredictions');
    }

    /**
     * Queueing the reconstruction must not clear the entity manager in the middle of the web request
     * (the add can be followed by more work on entities loaded before it, e.g. a second dispatch of the request).
     */
    public function testQueueingAReconstructionKeepsTheEntityManager(): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($player);

        // An edit that moves the solve to another day queues it (a back-dated add reconstructs in the request)
        $this->edit(PuzzleSolvingTimeFixture::TIME_07, time: '00:31:40', finishedAt: $this->now()->modify('-40 days')->setTime(0, 0));

        self::assertSame([PlayerFixture::PLAYER_REGULAR], $this->queuedReconstructions());
        self::assertTrue($entityManager->contains($player));
    }

    private function addSoloTime(string $puzzleId, string $time, null|DateTimeImmutable $finishedAt): string
    {
        $timeId = Uuid::uuid7();

        $this->messageBus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: $puzzleId,
            competitionId: null,
            time: $time,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: $finishedAt,
            firstAttempt: false,
            unboxed: false,
        ));

        return $timeId->toString();
    }

    private function edit(string $timeId, string $time, null|DateTimeImmutable $finishedAt, null|string $puzzleId = null, bool $unboxed = false): void
    {
        $this->messageBus->dispatch(new EditPuzzleSolvingTime(
            currentUserId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleSolvingTimeId: $timeId,
            competitionId: null,
            time: $time,
            comment: null,
            groupPlayers: [],
            finishedAt: $finishedAt,
            finishedPuzzlesPhoto: null,
            firstAttempt: false,
            unboxed: $unboxed,
            puzzleId: $puzzleId,
        ));
    }

    /**
     * The stored shown prediction = what the backfill's path computes for the committed time (the same reconstructor,
     * the same shown model) - the in-request reconstruction of the unsaved time must not differ from it.
     */
    private function assertEqualsTheReconstructionOfTheSavedTime(string $timeId): void
    {
        $container = self::getContainer();
        /** @var PredictionReconstructor $reconstructor */
        $reconstructor = $container->get(PredictionReconstructor::class);
        /** @var ReconstructionScopeProvider $scopeProvider */
        $scopeProvider = $container->get(ReconstructionScopeProvider::class);
        $scope = $scopeProvider->current();

        $sideBySide = $reconstructor->reconstructSideBySide(PlayerFixture::PLAYER_REGULAR, [$timeId], withCandidate: $scope->withCandidate())[$timeId] ?? null;
        self::assertNotNull($sideBySide);
        $expected = $sideBySide->shown($scope->shown);
        self::assertNotNull($expected);
        $row = $this->predictionRow($timeId);

        self::assertSame($expected->isPredictable(), $row['predictable']);
        self::assertSame($expected->result?->predictedSeconds, $row['predicted_seconds']);
        self::assertSame($expected->result?->rangeLowSeconds, $row['predicted_range_low_seconds']);
        self::assertSame($expected->result?->rangeHighSeconds, $row['predicted_range_high_seconds']);
        self::assertSame($expected->modelVersion, $row['prediction_model_version']);
    }

    /**
     * @return array<string, mixed>
     */
    private function predictionRowWithComputedAt(string $timeId): array
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->database->fetchAssociative(
            'SELECT predictable, prediction_method, predicted_seconds, predicted_range_low_seconds, predicted_range_high_seconds,
                predicted_range80_low_seconds, predicted_range80_high_seconds, predicted_attempt_number,
                prediction_last_time_seconds, prediction_source, prediction_model_version, prediction_computed_at
             FROM puzzle_solving_time WHERE id = :id',
            ['id' => $timeId],
        );
        self::assertNotFalse($row);

        return $row;
    }

    /**
     * @return PredictionRow
     */
    private function predictionRow(string $timeId): array
    {
        /** @var PredictionRow|false $row */
        $row = $this->database->fetchAssociative(
            'SELECT predictable, prediction_method, predicted_seconds, predicted_range_low_seconds, predicted_range_high_seconds,
                predicted_attempt_number, prediction_last_time_seconds, prediction_source, prediction_model_version
             FROM puzzle_solving_time WHERE id = :id',
            ['id' => $timeId],
        );
        self::assertNotFalse($row);

        return $row;
    }

    /**
     * @return array{source: string, predictable: bool, method: null|string, predicted_seconds: null|int, range50_low: null|int, range80_high: null|int, k_indices: null|int, difficulty_source: null|string, prior_log: null|float, window_bucket: null|string}
     */
    private function sideRow(string $timeId): array
    {
        /** @var array{source: string, predictable: bool, method: null|string, predicted_seconds: null|int, range50_low: null|int, range80_high: null|int, k_indices: null|int, difficulty_source: null|string, prior_log: null|float, window_bucket: null|string}|false $row */
        $row = $this->database->fetchAssociative(
            "SELECT source, predictable, method, predicted_seconds, range50_low, range80_high, k_indices, difficulty_source, prior_log, window_bucket
             FROM solving_time_prediction WHERE time_id = :id AND predictor = 'statistical' AND model_version = :version",
            ['id' => $timeId, 'version' => TimePredictionCalculator::MODEL_VERSION],
        );
        self::assertNotFalse($row, 'The side-by-side row was written');

        return $row;
    }

    /**
     * @return list<string> player ids of the queued async reconstructions
     */
    private function queuedReconstructions(): array
    {
        $playerIds = [];

        foreach ($this->asyncTransport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof BackfillSolvingTimePredictions) {
                $playerIds[] = $message->playerId;
            }
        }

        return $playerIds;
    }

    /**
     * @return list<list<string>>
     */
    private function queuedReevaluations(): array
    {
        $timeIds = [];

        foreach ($this->asyncTransport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof BackfillSolvingTimePredictions) {
                $timeIds[] = $message->reevaluateTimeIds;
            }
        }

        return $timeIds;
    }

    private function finishedAtOf(string $timeId): DateTimeImmutable
    {
        /** @var string|false $finishedAt */
        $finishedAt = $this->database->fetchOne('SELECT finished_at FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertIsString($finishedAt);

        return new DateTimeImmutable($finishedAt);
    }

    private function now(): DateTimeImmutable
    {
        /** @var ClockInterface $clock */
        $clock = self::getContainer()->get(ClockInterface::class);

        return $clock->now();
    }
}
