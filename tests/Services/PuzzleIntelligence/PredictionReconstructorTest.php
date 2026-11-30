<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Query\GetPlayerPrediction;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerPaceHistoryWriter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleDifficultyCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Message\BackfillSolvingTimePredictions;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleIntelligenceFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Value\DifficultySource;
use SpeedPuzzling\Web\Value\PaceSource;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\TimePredictionSource;
use SpeedPuzzling\Web\Tests\UnfinishedResultSeeding;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * PredictionReconstructor = today's model fed only with the data before a solve. Two kinds of guards:
 * reconstructing "as of now" must give exactly what the live model (GetPlayerPrediction on freshly
 * recalculated tables) gives - one model, not two - and nothing after a solve may change its
 * reconstruction. On a fitted model (FitsThePredictionModel).
 */
final class PredictionReconstructorTest extends KernelTestCase
{
    use FitsThePredictionModel;
    use UnfinishedResultSeeding;

    private PredictionReconstructor $reconstructor;
    private EntityManagerInterface $entityManager;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        /** @var PuzzleIntelligenceRecalculator $recalculator */
        $recalculator = $container->get(PuzzleIntelligenceRecalculator::class);
        $recalculator->recalculate();

        $this->fitPredictionModel();

        $this->reconstructor = $container->get(PredictionReconstructor::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->database = $container->get(Connection::class);
    }

    /**
     * A 4th solve of PUZZLE_500_02 by PLAYER_REGULAR right now: the reconstruction equals the live
     * personal prediction. The monthly global-ratio snapshot is the one documented approximation, so it
     * is pinned to the current table for this comparison.
     */
    public function testPersonalReconstructionAsOfNowEqualsTheLiveModel(): void
    {
        $live = $this->livePrediction(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($live);
        self::assertTrue($live->isPersonalized);

        $this->pinGlobalRatioSnapshotToTheCurrentTable();
        $timeId = $this->persistSoloTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 1500, $this->now());

        self::assertEquals($live, $this->reconstructed(PlayerFixture::PLAYER_REGULAR, $timeId)->result);
    }

    /**
     * PLAYER_REGULAR's first solve of PUZZLE_500_04 right now: baseline × difficulty, both rebuilt from
     * raw solves, equal the live tables. Five other solvers make the puzzle scorable - only four other
     * fixture players have a 500-piece pace, so a fifth gets one.
     */
    public function testStatisticalReconstructionAsOfNowEqualsTheLiveModel(): void
    {
        $this->makeFourthFiveHundredPiecePuzzleScorable();

        $live = $this->livePrediction(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_04);
        self::assertNotNull($live);
        self::assertFalse($live->isPersonalized);

        $timeId = $this->persistSoloTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_04, 2000, $this->now());

        $reconstructed = $this->reconstructed(PlayerFixture::PLAYER_REGULAR, $timeId)->result;
        self::assertNotNull($reconstructed);
        self::assertSame($live->predictedSeconds, $reconstructed->predictedSeconds);
        self::assertSame($live->rangeLowSeconds, $reconstructed->rangeLowSeconds);
        self::assertSame($live->rangeHighSeconds, $reconstructed->rangeHighSeconds);
        self::assertFalse($reconstructed->isPersonalized);
    }

    /**
     * Unfinished results are censored first tries of the difficulty (docs/features/puzzle-intelligence/README.md
     * "Unfinished results"): four newcomers who stopped at 300/500 when the 60-minute WJPC qualification ended on PUZZLE_500_04 - with
     * five finished first attempts of distinct indices (0.83 … 1.17) nine solvers, the median moves from the 3rd finished
     * index to the 5th. The reconstruction as of now still equals the live model, which reads the difficulty they moved.
     */
    public function testAStatisticalReconstructionWithUnfinishedResultsAsOfNowEqualsTheLiveModel(): void
    {
        foreach ([2000, 2200, 2400, 2600, 2800] as $seconds) {
            $this->persistSoloTime($this->playerWith500PiecePace(2400), PuzzleFixture::PUZZLE_500_04, $seconds, $this->now()->modify('-30 days'), firstAttempt: true);
        }

        $this->recalculate();
        $scoreBefore = $this->database->fetchOne('SELECT difficulty_score FROM puzzle_difficulty WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_500_04]);
        self::assertIsFloat($scoreBefore);

        foreach ([2400, 2500, 2600, 2700] as $pace) {
            $this->seedUnfinishedResult($this->playerWith500PiecePace($pace), PuzzleFixture::PUZZLE_500_04, piecesPlaced: 300, daysAgo: 10, round: $this->roundWithALimit());
        }

        $this->recalculate();

        /** @var array{censored_count: int, sample_size: int, difficulty_score: float} $difficulty */
        $difficulty = $this->database->fetchAssociative('SELECT censored_count, sample_size, difficulty_score FROM puzzle_difficulty WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_500_04]);
        self::assertSame(4, $difficulty['censored_count']);
        self::assertSame(5, $difficulty['sample_size']);
        self::assertGreaterThan($scoreBefore, (float) $difficulty['difficulty_score']);

        $live = $this->livePrediction(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_04);
        self::assertNotNull($live);
        self::assertFalse($live->isPersonalized);

        $timeId = $this->persistSoloTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_04, 2000, $this->now());

        $reconstructed = $this->reconstructed(PlayerFixture::PLAYER_REGULAR, $timeId)->result;
        self::assertNotNull($reconstructed);
        self::assertSame($live->predictedSeconds, $reconstructed->predictedSeconds);
        self::assertSame($live->rangeLowSeconds, $reconstructed->rangeLowSeconds);
        self::assertSame($live->rangeHighSeconds, $reconstructed->rangeHighSeconds);
    }

    /**
     * An unfinished result after the predicted solve is not known then: the reconstruction of an earlier first solve
     * stays as it was.
     */
    public function testAnUnfinishedResultAfterTheSolveDoesNotReachBack(): void
    {
        $this->makeFourthFiveHundredPiecePuzzleScorable();
        $targetId = $this->persistSoloTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_04, 2000, $this->now()->modify('-20 days'));
        $this->recalculate();
        $before = $this->reconstructed(PlayerFixture::PLAYER_REGULAR, $targetId);

        foreach ([2400, 2500, 2600, 2700] as $pace) {
            $this->seedUnfinishedResult($this->playerWith500PiecePace($pace), PuzzleFixture::PUZZLE_500_04, piecesPlaced: 300, daysAgo: 2, round: $this->roundWithALimit());
        }

        $this->recalculate();

        self::assertEquals($before->result, $this->reconstructed(PlayerFixture::PLAYER_REGULAR, $targetId)->result);
    }

    /**
     * TIME_07 is PLAYER_REGULAR's 2nd of three PUZZLE_500_02 solves: its reconstruction knows TIME_06
     * only, and much faster solves added afterwards - of that puzzle and of others - change nothing.
     */
    public function testNothingAfterTheSolveChangesItsReconstruction(): void
    {
        $before = $this->reconstructed(PlayerFixture::PLAYER_REGULAR, PuzzleSolvingTimeFixture::TIME_07);
        self::assertNotNull($before->result);
        self::assertTrue($before->result->isPersonalized);
        self::assertSame(1, $before->result->personalSolveCount);
        self::assertSame(2200, $before->result->lastTimeSeconds);
        self::assertSame(TimePredictionSource::Reconstructed, $before->source);

        foreach ([PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_03] as $puzzleId) {
            $this->persistSoloTime(PlayerFixture::PLAYER_REGULAR, $puzzleId, 700, $this->now()->modify('-12 days'));
        }

        self::assertEquals($before, $this->reconstructed(PlayerFixture::PLAYER_REGULAR, PuzzleSolvingTimeFixture::TIME_07));
    }

    /**
     * The same for a statistical reconstruction (TIME_06, PLAYER_REGULAR's first PUZZLE_500_02 solve,
     * 20 days ago): later solves of the player's own and later first attempts of others stay out.
     */
    public function testNothingAfterAFirstSolveChangesItsStatisticalReconstruction(): void
    {
        $before = $this->reconstructed(PlayerFixture::PLAYER_REGULAR, PuzzleSolvingTimeFixture::TIME_06);

        $this->persistSoloTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_04, 700, $this->now()->modify('-18 days'));
        $this->persistSoloTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_05, 700, $this->now()->modify('-18 days'));
        $this->persistSoloTime($this->playerWith500PiecePace(1500), PuzzleFixture::PUZZLE_500_02, 600, $this->now()->modify('-2 days'));

        self::assertEquals($before, $this->reconstructed(PlayerFixture::PLAYER_REGULAR, PuzzleSolvingTimeFixture::TIME_06));
    }

    /**
     * The difficulty indices of a reconstruction use only pace rows that existed before the predicted
     * solve. Five newcomers solved PUZZLE_500_04 as their very first puzzle 20 days ago and got their
     * first pace from solves 4 to 1 days ago: today the puzzle has five indices (their first pace),
     * PLAYER_REGULAR's solve of it 5 days ago knew none of them.
     */
    public function testAFirstPaceFormedAfterThePredictedSolveStaysOut(): void
    {
        $newcomers = [];

        foreach ([1900, 2100, 2000, 2300, 1800] as $seconds) {
            $playerId = $this->newPlayer();
            $this->persistSoloTime($playerId, PuzzleFixture::PUZZLE_500_04, $seconds, $this->now()->modify('-20 days'), firstAttempt: true);

            foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03, PuzzleIntelligenceFixture::INTEL_PUZZLE_A] as $index => $puzzleId) {
                $this->persistSoloTime($playerId, $puzzleId, $seconds, $this->now()->modify('-' . (4 - $index) . ' days'), firstAttempt: true);
            }

            $newcomers[] = $playerId;
        }

        /** @var PlayerPaceHistoryWriter $paceHistoryWriter */
        $paceHistoryWriter = self::getContainer()->get(PlayerPaceHistoryWriter::class);
        $paceHistoryWriter->sync($newcomers);

        /** @var PuzzleDifficultyCalculator $difficultyCalculator */
        $difficultyCalculator = self::getContainer()->get(PuzzleDifficultyCalculator::class);
        self::assertSame(5, $difficultyCalculator->calculateForPuzzle(PuzzleFixture::PUZZLE_500_04)['sample_size'], 'Known today');

        $targetId = $this->persistSoloTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_04, 2000, $this->now()->modify('-5 days'));
        $reconstructed = $this->reconstructed(PlayerFixture::PLAYER_REGULAR, $targetId);

        // No index known then: at most the brand prior alone (side by side), nothing shown
        self::assertSame(0, $reconstructed->result->kIndices ?? 0);
        self::assertFalse($reconstructed->forDisplay()->isPredictable());
    }

    /**
     * A solve flagged first_attempt is the preferred first attempt of its puzzle - but only from the
     * day it happened. A player with five 500-piece first attempts 2 months ago, predicted on
     * INTEL_PUZZLE_A yesterday: flagging much faster re-solves of those puzzles today must not reach
     * back into yesterday's baseline.
     */
    public function testALaterSolveFlaggedFirstAttemptDoesNotReachBack(): void
    {
        $playerId = $this->newPlayer();

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05] as $index => $puzzleId) {
            $this->persistSoloTime($playerId, $puzzleId, 2000 + 100 * $index, $this->now()->modify('-' . (60 - $index) . ' days'));
        }

        $targetId = $this->persistSoloTime($playerId, PuzzleIntelligenceFixture::INTEL_PUZZLE_A, 2100, $this->now()->modify('-1 day'));

        $before = $this->reconstructed($playerId, $targetId);
        self::assertNotNull($before->result, 'five first attempts and a scored puzzle');
        self::assertFalse($before->result->isPersonalized);

        // Three of the five: enough to move the (weighted) median of the baseline if they leaked in
        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03] as $puzzleId) {
            $this->persistSoloTime($playerId, $puzzleId, 600, $this->now(), firstAttempt: true);
        }

        self::assertEquals($before, $this->reconstructed($playerId, $targetId));
    }

    /**
     * Same-day solves share finished_at (a date), tracked_at orders them: PLAYER_ADMIN's 13:00 solve of
     * PUZZLE_1000_01 knows the 21-day-old one and the one from 09:00, not the one from 18:00.
     */
    public function testSameDaySolvesAreOrderedByTrackedAt(): void
    {
        $prediction = $this->reconstructed(PlayerFixture::PLAYER_ADMIN, PuzzleSolvingTimeFixture::TIME_48_SAME_DAY_MEDIUM)->result;

        self::assertNotNull($prediction);
        self::assertTrue($prediction->isPersonalized);
        self::assertSame(2, $prediction->personalSolveCount);
        self::assertSame(5200, $prediction->lastTimeSeconds);
    }

    /**
     * A player's very first 500-piece solve has neither an earlier attempt nor a baseline.
     */
    public function testTheFirstSolveOfAPieceCountCannotBePredicted(): void
    {
        $playerId = $this->newPlayer();
        $timeId = $this->persistSoloTime($playerId, PuzzleFixture::PUZZLE_500_01, 2000, $this->now()->modify('-3 days'));

        $prediction = $this->reconstructed($playerId, $timeId);

        self::assertFalse($prediction->isPredictable());
        self::assertSame(TimePredictionSource::Reconstructed, $prediction->source);
    }

    /**
     * Unboxed and suspicious times are predicted too - they only never count as inputs.
     */
    public function testAnUnboxedTimeIsPredictedButIsNoInput(): void
    {
        // TIME_45_UNBOXED: PLAYER_WITH_STRIPE, PUZZLE_500_02
        $unboxed = $this->reconstructed(PlayerFixture::PLAYER_WITH_STRIPE, PuzzleSolvingTimeFixture::TIME_45_UNBOXED);
        self::assertTrue($unboxed->isPredictable());

        $nextId = $this->persistSoloTime(PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::PUZZLE_500_02, 1900, $this->now());
        $next = $this->reconstructed(PlayerFixture::PLAYER_WITH_STRIPE, $nextId)->result;

        self::assertNotNull($next);
        self::assertTrue($next->isPersonalized);
        // INTEL_TIME_10 (2000 s) is the only qualifying earlier solve - the unboxed one does not count
        self::assertSame(1, $next->personalSolveCount);
        self::assertSame(2000, $next->lastTimeSeconds);
    }

    /**
     * PUZZLE_500_05 has two difficulty indices: the live prediction shrinks them toward the prior (model v3) - and
     * the reconstruction of a solve right now gives exactly that prediction, windows included.
     */
    public function testAShrunkStatisticalReconstructionAsOfNowEqualsTheLiveModel(): void
    {
        $this->switchOnThinSizeRules();

        $live = $this->livePrediction(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_05);
        self::assertNotNull($live);
        self::assertFalse($live->isPersonalized);
        self::assertSame(DifficultySource::Shrunk, $live->difficultySource);
        self::assertSame(2, $live->kIndices);
        self::assertNotNull($live->priorLog, 'Shrunk toward the fitted brand prior');

        $timeId = $this->persistSoloTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_05, 2000, $this->now());

        self::assertEquals($live, $this->reconstructed(PlayerFixture::PLAYER_REGULAR, $timeId)->result);
    }

    /**
     * A player with a 500-piece pace only, first try at another size: with the thin-size rules on, the live prediction
     * comes from the 500-piece pace scaled by the size exponent - and the reconstruction of a solve right now gives
     * exactly that prediction.
     */
    public function testA500ScaledStatisticalReconstructionAsOfNowEqualsTheLiveModel(): void
    {
        $this->switchOnThinSizeRules();
        $playerId = $this->playerWith500PiecePace(1800);
        $this->recalculate();

        /** @var false|string $puzzleId */
        $puzzleId = $this->database->fetchOne(
            'SELECT p.id FROM puzzle p INNER JOIN puzzle_difficulty pd ON pd.puzzle_id = p.id
            WHERE p.pieces_count <> 500 AND pd.sample_size >= 1 AND p.hide_until IS NULL ORDER BY pd.sample_size DESC, p.id LIMIT 1',
        );
        self::assertIsString($puzzleId, 'A puzzle of another size with difficulty indices');

        $live = $this->livePrediction($playerId, $puzzleId);
        self::assertNotNull($live);
        self::assertFalse($live->isPersonalized);
        self::assertSame(PaceSource::Scaled500, $live->paceSource);

        $timeId = $this->persistSoloTime($playerId, $puzzleId, 3000, $this->now());

        self::assertEquals($live, $this->reconstructed($playerId, $timeId)->result);
    }

    /**
     * A player whose last first tries ran far faster than their pace: the batch stores a negative drift on their
     * pace history, the live prediction carries it, the reconstruction reads it from the row before the solve - and
     * much slower solves after it change nothing of it, not even once the batch has run again.
     */
    public function testTheDriftOfTheRowBeforeTheSolveIsPartOfTheCentre(): void
    {
        $playerId = $this->newPlayer();
        $slow = [CompetitionApiFixture::PUZZLE_HIDDEN_ENTIRELY, CompetitionApiFixture::PUZZLE_HIDDEN_IMAGE, CompetitionApiFixture::PUZZLE_PLATFORM_HIDDEN, CompetitionApiFixture::PUZZLE_PLATFORM_IMAGE_HIDDEN, PuzzleFixture::PUZZLE_500_04];

        foreach ($slow as $index => $puzzleId) {
            $this->persistSoloTime($playerId, $puzzleId, 2400, $this->now()->modify('-' . (100 - $index) . ' days'), firstAttempt: true);
        }

        foreach ([PuzzleFixture::PUZZLE_500_05, PuzzleIntelligenceFixture::INTEL_PUZZLE_B, PuzzleFixture::PUZZLE_500_03] as $index => $puzzleId) {
            $this->persistSoloTime($playerId, $puzzleId, 1700, $this->now()->modify('-' . (10 - $index) . ' days'), firstAttempt: true);
        }

        $this->recalculate();

        /** @var float|string $drift */
        $drift = $this->database->fetchOne(
            'SELECT drift FROM player_pace_history WHERE player_id = :player AND pieces_count = 500 ORDER BY qualifying_count DESC LIMIT 1',
            ['player' => $playerId],
        );
        self::assertLessThan(-0.05, (float) $drift);

        $live = $this->livePrediction($playerId, PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($live);
        self::assertSame(DifficultySource::Solves, $live->difficultySource);

        /** @var int|string $baseline */
        $baseline = $this->database->fetchOne('SELECT baseline_seconds FROM player_baseline WHERE player_id = :player AND pieces_count = 500', ['player' => $playerId]);
        self::assertSame((int) round((int) $baseline * $live->difficultyForPlayer * exp((float) $drift)), $live->predictedSeconds);

        $targetId = $this->persistSoloTime($playerId, PuzzleFixture::PUZZLE_500_01, 2000, $this->now());
        $reconstructed = $this->reconstructed($playerId, $targetId);
        self::assertEquals($live, $reconstructed->result);

        // Solves after the target, and the batch over them: the row before the target keeps its drift
        $this->persistSoloTime($playerId, PuzzleFixture::PUZZLE_500_02, 9000, $this->now()->modify('+1 hour'), firstAttempt: true);
        $this->persistSoloTime($playerId, PuzzleIntelligenceFixture::INTEL_PUZZLE_A, 9000, $this->now()->modify('+2 hours'), firstAttempt: true);
        $this->recalculate();

        self::assertEquals($reconstructed, $this->reconstructed($playerId, $targetId));
    }

    /**
     * A repeat's window rests on the player's stored repeat predictions before it: once the backfill has stored
     * PLAYER_REGULAR's, the live window and the reconstruction of a repeat right now still agree.
     */
    public function testARepeatWindowFromStoredRepeatPredictionsAsOfNowEqualsTheLiveModel(): void
    {
        // Pinned first: the backfill fills the month's snapshot itself
        $this->pinGlobalRatioSnapshotToTheCurrentTable();

        /** @var MessageBusInterface $messageBus */
        $messageBus = self::getContainer()->get(MessageBusInterface::class);
        $messageBus->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR));

        /** @var int|string $repeats */
        $repeats = $this->database->fetchOne(
            "SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :player AND prediction_method = 'personal'",
            ['player' => PlayerFixture::PLAYER_REGULAR],
        );
        self::assertGreaterThan(0, (int) $repeats);

        $live = $this->livePrediction(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($live);
        self::assertTrue($live->isPersonalized);

        $timeId = $this->persistSoloTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 1500, $this->now());

        self::assertEquals($live, $this->reconstructed(PlayerFixture::PLAYER_REGULAR, $timeId)->result);
    }

    /**
     * The WJPC 2024 qualification: 60 minutes - an unfinished result linked to it is backed by its limit
     */
    private function roundWithALimit(): CompetitionRound
    {
        $round = $this->entityManager->find(CompetitionRound::class, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        self::assertNotNull($round);

        return $round;
    }

    private function recalculate(): void
    {
        /** @var PuzzleIntelligenceRecalculator $recalculator */
        $recalculator = self::getContainer()->get(PuzzleIntelligenceRecalculator::class);
        $recalculator->recalculate();
        $this->entityManager->clear();
    }

    public function testIdsThatAreNotSoloTimesWithSecondsAreLeftOut(): void
    {
        $predictions = $this->reconstructor->reconstruct(PlayerFixture::PLAYER_REGULAR, [
            PuzzleSolvingTimeFixture::TIME_12, // team
            PuzzleSolvingTimeFixture::TIME_46_RELAX_NO_FINISHED_AT, // no seconds
            PuzzleSolvingTimeFixture::TIME_02, // someone else's
        ]);

        self::assertSame([], $predictions);
    }

    private function reconstructed(string $playerId, string $timeId): SolvingTimePrediction
    {
        $predictions = $this->reconstructor->reconstruct($playerId, [$timeId]);
        self::assertArrayHasKey($timeId, $predictions);

        return $predictions[$timeId];
    }

    private function livePrediction(string $playerId, string $puzzleId): null|TimePredictionResult
    {
        /** @var GetPlayerPrediction $getPlayerPrediction */
        $getPlayerPrediction = self::getContainer()->get(GetPlayerPrediction::class);

        return $getPlayerPrediction->forPuzzle($playerId, $puzzleId);
    }

    private function pinGlobalRatioSnapshotToTheCurrentTable(): void
    {
        /** @var list<array{pieces_count: int, from_attempt: int, gap_bucket: string, median_ratio: float}> $rows */
        $rows = $this->database->fetchAllAssociative('SELECT pieces_count, from_attempt, gap_bucket, median_ratio FROM global_improvement_ratio');

        $snapshot = [];

        foreach ($rows as $row) {
            $snapshot[$row['pieces_count']][$row['from_attempt']][$row['gap_bucket']] = (float) $row['median_ratio'];
        }

        /** @var CacheInterface $cache */
        $cache = self::getContainer()->get('global_improvement_ratio_snapshot_cache');
        $cache->get('global_ratios_before_' . $this->now()->format('Y-m'), static fn (): array => $snapshot);
    }

    private function makeFourthFiveHundredPiecePuzzleScorable(): void
    {
        foreach (
            [
                PlayerFixture::PLAYER_PRIVATE => 1650,
                PlayerFixture::PLAYER_ADMIN => 2050,
                PlayerFixture::PLAYER_WITH_FAVORITES => 2950,
                PlayerFixture::PLAYER_WITH_STRIPE => 2100,
                $this->playerWith500PiecePace(2400) => 2300,
            ] as $playerId => $seconds
        ) {
            $this->persistSoloTime($playerId, PuzzleFixture::PUZZLE_500_04, $seconds, $this->now()->modify('-30 days'), firstAttempt: true);
        }
    }

    /**
     * A new player with five 500-piece first attempts 100 days ago (all at $paceSeconds): a pace
     * history the difficulty indices of their later solves divide by.
     */
    private function playerWith500PiecePace(int $paceSeconds): string
    {
        $playerId = $this->newPlayer();

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03, PuzzleIntelligenceFixture::INTEL_PUZZLE_A, PuzzleIntelligenceFixture::INTEL_PUZZLE_B] as $index => $puzzleId) {
            $this->persistSoloTime($playerId, $puzzleId, $paceSeconds, $this->now()->modify('-' . (100 - $index) . ' days'), firstAttempt: true);
        }

        /** @var PlayerPaceHistoryWriter $paceHistoryWriter */
        $paceHistoryWriter = self::getContainer()->get(PlayerPaceHistoryWriter::class);
        $paceHistoryWriter->sync([$playerId]);

        return $playerId;
    }

    private function newPlayer(): string
    {
        $player = new Player(Uuid::uuid7(), 'rec' . bin2hex(random_bytes(3)), null, null, $this->now());
        $this->entityManager->persist($player);
        $this->entityManager->flush();

        return $player->id->toString();
    }

    private function persistSoloTime(string $playerId, string $puzzleId, int $seconds, DateTimeImmutable $solvedAt, bool $firstAttempt = false): string
    {
        $player = $this->entityManager->find(Player::class, $playerId);
        self::assertNotNull($player);
        $puzzle = $this->entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($puzzle);

        $time = new PuzzleSolvingTime(
            id: Uuid::uuid7(),
            secondsToSolve: $seconds,
            player: $player,
            puzzle: $puzzle,
            trackedAt: $solvedAt,
            verified: true,
            team: null,
            finishedAt: $solvedAt,
            comment: null,
            finishedPuzzlePhoto: null,
            firstAttempt: $firstAttempt,
            unboxed: false,
        );

        $this->entityManager->persist($time);
        $this->entityManager->flush();

        return $time->id->toString();
    }

    private function now(): DateTimeImmutable
    {
        /** @var ClockInterface $clock */
        $clock = self::getContainer()->get(ClockInterface::class);

        return $clock->now();
    }
}
