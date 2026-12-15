<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use ReflectionClassConstant;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\BackfillSolvingTimePredictions;
use SpeedPuzzling\Web\Query\GetPlayerPredictions;
use SpeedPuzzling\Web\Query\GetPlayerUsualChange;
use SpeedPuzzling\Web\Query\GetSolvingTimePrediction;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\UsualChangeFitter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChange;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeReconstructor;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolveMoment;
use SpeedPuzzling\Web\Value\UsualChangeModel;

/**
 * The shown model switch at v13 (README "Candidate v13"): every test of v7 - v11 holds, on v12's repeats moved by how the
 * player's times usually change (version 13) and v12's first tries (version 12).
 *
 * About 40 s, like ShownModelV12Test and for its reason: v13 sits on top of every inherited path.
 */
final class ShownModelV13Test extends ShownModelV11Test
{
    use HasOwnRecordFit;

    protected const string MODEL = 'v13';

    /** One statement more than v12 for a repeat, none for a first try */
    protected const int REPEAT_PAGE_STATEMENTS = 7;
    protected const int FIRST_TRY_PAGE_STATEMENTS = 3;

    protected const int REPEAT_VERSION = ShownPredictionModel::USUAL_CHANGE_VERSION;
    protected const int FIRST_TRY_VERSION = ShownPredictionModel::OWN_RECORD_VERSION;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storeOwnRecordFit(self::ownRecordModel());
        $this->storeUsualChangeFit(self::model());
    }

    /**
     * Big terms, another set per gap group: a solve, a gap or an earlier prediction read differently anywhere moves the
     * numbers by seconds.
     */
    private static function model(): UsualChangeModel
    {
        $coefficients = [];

        foreach (UsualChange::GROUPS as $index => $group) {
            $coefficients[$group] = array_combine(UsualChangeModel::TERMS, [0.09 + 0.003 * $index, 0.31, 0.83, 0.57, 0.9, 0.43 + 0.05 * $index]);
        }

        return new UsualChangeModel([-0.06, -0.11, -0.02, -0.05, -0.1, -0.015, -0.03, -0.07, -0.01], $coefficients);
    }

    protected function withOwnRecord(TimePredictionResult $shown, string $puzzleId, int $v7Seconds): TimePredictionResult
    {
        $v12 = $this->movedByOwnRecord($shown, $puzzleId);

        if ($v12->isPersonalized === false) {
            return $v12;
        }

        $moved = $this->usualChange()->ofPlayer(PlayerFixture::PLAYER_REGULAR)?->apply($puzzleId, $v12, $v7Seconds);
        self::assertNotNull($moved);
        self::assertNotEquals($v12, $moved, 'v13 moves every repeat here');

        return $moved;
    }

    public function testTheVersionsArePinnedEqual(): void
    {
        self::assertSame(new ReflectionClassConstant(CandidatePredictionCalculator::class, 'USUAL_CHANGE_VERSION')->getValue(), ShownPredictionModel::USUAL_CHANGE_VERSION);

        foreach ([ShownPredictionModel::CANDIDATE_VERSIONS, ShownPredictionModel::BREAK_COUNTING_VERSIONS, ShownPredictionModel::AWAY_COUNTING_VERSIONS] as $versions) {
            self::assertContains(ShownPredictionModel::USUAL_CHANGE_VERSION, $versions);
        }

        self::assertSame(13, ShownPredictionModel::V13->versionOf(true));
        self::assertSame(12, ShownPredictionModel::V13->versionOf(false));
        self::assertSame(ShownPredictionModel::V13, ShownPredictionModel::fromSetting('v13'));
        self::assertSame(ShownPredictionModel::V13, ShownPredictionModel::V13->effective(true, true, true, true, true, true, true));
        self::assertSame(ShownPredictionModel::V12, ShownPredictionModel::V13->effective(true, true, true, true, true, true, false));
        self::assertSame(ShownPredictionModel::V11, ShownPredictionModel::V13->effective(true, true, true, true, true, false, true), 'v13 moves v12: nothing without it');
        self::assertSame(ShownPredictionModel::V10, ShownPredictionModel::V13->effective(true, true, true, true, false, true, true));
        self::assertSame(ShownPredictionModel::V7, ShownPredictionModel::V13->effective(true, false));
        self::assertSame(ShownPredictionModel::V3, ShownPredictionModel::V13->effective(false));
        self::assertSame(ShownPredictionModel::V12, ShownPredictionModel::V12->effective(true), 'v13 is never shown at v12');
    }

    /**
     * One number everywhere: what an add stores, what the reconstruction makes of the stored rows and what the daily fit
     * reads - after a short gap and a long one, with earlier repeats of both kinds, one recorded later than it happened, a
     * suspicious and an unboxed solve, and a repeat without v7's or v12's row.
     */
    #[TestWith(['2026-10-14 12:00:00', 'under_30'])]
    #[TestWith(['2026-12-30 12:00:00', 'later_60'])]
    public function testTheLivePredictionTheReconstructionAndTheFitAgree(string $solvedAt, string $group): void
    {
        $this->giveThePlayerAHistory();
        $moment = new SolveMoment(new DateTimeImmutable($solvedAt), new DateTimeImmutable($solvedAt));
        $puzzleId = PuzzleFixture::PUZZLE_1500_02;
        $timeId = $this->persistSoloTime($puzzleId, 3000, $moment->solvedAt);
        // Known only after the solve: another at the same moment, and one solved before it but added later
        $this->storeRepeat($this->persistSoloTime($puzzleId, 1500, $moment->solvedAt), 5000, 4000);
        $late = $this->persistSoloTime($puzzleId, 1500, $moment->solvedAt->modify('-1 day'));
        $this->db()->executeStatement("UPDATE puzzle_solving_time SET tracked_at = tracked_at + INTERVAL '2 days' WHERE id = :id", ['id' => $late]);
        $this->storeRepeat($late, 5000, 4000);

        $v12 = new TimePredictionResult(2900, 2500, 3400, 0.0, true, range80LowSeconds: 2100, range80HighSeconds: 4000);
        $live = $this->usualChange()->ofSolve(PlayerFixture::PLAYER_REGULAR, $puzzleId, $v12, 3100, $moment, $timeId);
        self::assertNotNull($live);
        self::assertNotSame(2900, $live->predictedSeconds);

        // The reader that asks about every puzzle at once
        self::assertEquals($live, $this->usualChange()->ofPlayer(PlayerFixture::PLAYER_REGULAR, $timeId, $moment)?->apply($puzzleId, $v12, 3100));

        /** @var UsualChangeReconstructor $reconstructor */
        $reconstructor = self::getContainer()->get(UsualChangeReconstructor::class);
        self::assertEquals([$timeId => $live], $reconstructor->reconstruct(PlayerFixture::PLAYER_REGULAR, [$timeId => [$v12, 3100]], self::model()));

        // The daily fit's own reading of the same row
        $this->storeRow($timeId, 12, $v12);
        $this->storeRow($timeId, 7, new TimePredictionResult(3100, 2700, 3600, 0.0, true, range80LowSeconds: 2300, range80HighSeconds: 4200));
        /** @var UsualChangeRecalculator $recalculator */
        $recalculator = self::getContainer()->get(UsualChangeRecalculator::class);
        $read = null;

        foreach (UsualChangeFitter::repeats($recalculator->solves()) as [$solve, $last, $known]) {
            if ($solve->player === PlayerFixture::PLAYER_REGULAR && $solve->seconds === 3000 && (int) $solve->solved === $moment->solvedAt->getTimestamp()) {
                $read = [$last, $known];
            }
        }

        self::assertNotNull($read);
        self::assertEquals($live, self::model()->apply($v12, 3100, ...$read));
        self::assertSame($group, UsualChange::group(UsualChange::kind($read[0]->gapDays, $read[0]->solves)));
        self::assertNotSame([], $read[1], 'The earlier repeats are seen');
    }

    /**
     * One run that makes the rows of every version from nothing stores what a run that finds v12's already there stores; a
     * newer fit's recompute makes the reconstructed ones again, a live one never.
     */
    public function testOnePassFromNothingIsTheSameAsV12FirstAndThenV13(): void
    {
        $this->giveThePlayerAHistory();
        $rows = fn (string $except = '00000000-0000-0000-0000-000000000000'): array => $this->db()->fetchAllAssociative("SELECT time_id, predictable, method, predicted_seconds, range50_low, range50_high, range80_low, range80_high FROM solving_time_prediction WHERE predictor = 'candidate' AND model_version = 13 AND time_id <> :except ORDER BY time_id", ['except' => $except]);
        $this->db()->executeStatement("DELETE FROM solving_time_prediction WHERE predictor = 'candidate'");

        $this->backfill(recompute: false);
        $atOnce = $rows();
        self::assertGreaterThan(5, count($atOnce));
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());

        $this->db()->executeStatement("DELETE FROM solving_time_prediction WHERE predictor = 'candidate' AND model_version = 13");
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        $this->backfill(recompute: false);
        self::assertSame($atOnce, $rows());
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());

        $this->db()->executeStatement("DELETE FROM solving_time_prediction WHERE predictor = 'candidate' AND model_version IN (12, 13)");
        $this->backfill(recompute: false);
        self::assertSame($atOnce, $rows(), 'v12 and v13 in one run');

        $live = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:41:00');
        $stored = $this->sideRow($live, 'candidate', 13);
        self::assertSame('live', $stored !== false ? $stored['source'] : null);
        $this->storeUsualChangeFit(new UsualChangeModel(self::model()->usual, array_map(static fn (array $group): array => ['intercept' => 0.2] + $group, self::model()->coefficients)));
        $this->db()->executeStatement('UPDATE prediction_model_fit SET fitted_at = ' . TestClock::SQL_NOW . ' WHERE model_version = 13');
        $this->backfill(recompute: true);
        self::assertNotSame($atOnce, $rows($live));
        self::assertSame($stored, $this->sideRow($live, 'candidate', 13));
    }

    /**
     * v12's rows keep their own numbers next to v13's; a first try has no v13 row and shows v12's.
     */
    public function testV13StandsNextToV12(): void
    {
        $repeat = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');
        $firstTry = $this->addSoloTime(PuzzleFixture::PUZZLE_500_05, '00:41:00');
        [$v12, $v13] = [$this->sideRow($repeat, 'candidate', 12), $this->sideRow($repeat, 'candidate', 13)];
        self::assertNotFalse($v12);
        self::assertNotFalse($v13);
        self::assertSame('personal', $v13['method']);
        self::assertNotSame($v12['predicted_seconds'], $v13['predicted_seconds']);
        self::assertSame([13, 'live', $v13['predicted_seconds']], $this->shownColumns($repeat));
        self::assertSame(12, $this->shownColumns($firstTry)[0]);
        self::assertFalse($this->sideRow($firstTry, 'candidate', 13));
        $this->backfill(recompute: false);
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending(), 'Nothing lists a first try for a v13 row');
    }

    /**
     * Before v13's own first fit - and when v12's is gone - the model before it is shown, nothing lists or writes v13 rows.
     */
    #[TestWith([13, 12])]
    #[TestWith([12, 11])]
    public function testWithoutItsFitTheModelBeforeIsShown(int $missing, int $shown): void
    {
        $this->db()->executeStatement('DELETE FROM prediction_model_fit WHERE model_version = :version', ['version' => $missing]);
        $this->resetReaders();
        /** @var PredictionModelParametersProvider $provider */
        $provider = self::getContainer()->get(PredictionModelParametersProvider::class);
        self::assertNull($provider->usualChangeFittedAt());
        self::assertNull($provider->usualChange());
        self::assertNull($this->usualChange()->ofPlayer(PlayerFixture::PLAYER_REGULAR));

        self::assertSame($shown, $this->shownColumns($this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00'))[0]);
        $this->backfill(recompute: false);
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        self::assertSame(0, $this->db()->fetchOne('SELECT count(*) FROM solving_time_prediction WHERE model_version = 13'));
    }

    /**
     * v13's statement fails in the database: with v12 shown the time, its shown prediction and every row up to v12's stay
     * and one warning says so; with v13 shown the time waits for the background - never v12's number for good. The same for
     * a time added today and a back-dated one, and the next backfill writes the row.
     */
    #[TestWith(['v12', false, 12])]
    #[TestWith(['v13', false, null])]
    #[TestWith(['v12', true, 12])]
    #[TestWith(['v13', true, null])]
    public function testAFailingV13CostsOnlyItsRow(string $shownModel, bool $backDated, null|int $shown): void
    {
        $this->boot($shownModel);
        self::getContainer()->set(GetPlayerUsualChange::class, new GetPlayerUsualChange(new FailingRecentTimesConnection($this->db(), failOn: 'fetchAssociative'), self::getContainer()->get(ClockInterface::class)));
        $logs = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($logs);
        $timeId = Uuid::uuid7();
        $this->bus()->dispatch(new AddPuzzleSolvingTime($timeId, PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_500_02, null, '00:39:00', null, null, [], $backDated ? TestClock::now()->modify('-3 days')->setTime(0, 0) : null, false, false));
        $timeId = $timeId->toString();

        self::assertSame(2340, $this->db()->fetchOne('SELECT seconds_to_solve FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
        self::assertSame($shown, $this->shownColumns($timeId)[0]);

        foreach ([7, 8, 9, 10, 11, 12] as $version) {
            self::assertSame($shown !== null, $this->sideRow($timeId, 'candidate', $version) !== false, "v{$version}");
        }

        self::assertFalse($this->sideRow($timeId, 'candidate', 13));
        $warnings = array_values(array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_contains($record->message, 'Could not compute the')));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('v13', $warnings[0]->message);
        self::assertInstanceOf(DriverException::class, $warnings[0]->context['exception'] ?? null);

        $this->boot($shownModel);
        $this->backfill(recompute: false);
        self::assertNotFalse($this->sideRow($timeId, 'candidate', 13));
        self::assertSame($shown ?? 13, $this->shownColumns($timeId)[0]);
    }

    /**
     * v13 - or v12 under it - fails in the reconstruction: nothing is closed, a shown v13 stays pending, an obsolete row of
     * an edited time goes, and the next run makes them.
     */
    #[TestWith([13])]
    #[TestWith([12])]
    public function testAFailingReconstructionIsTriedAgain(int $failing): void
    {
        $edited = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2500, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-4 days'));
        $this->backfill(recompute: false);
        self::assertNotFalse($this->sideRow($edited, 'candidate', 13));

        $this->boot('v13');
        $class = $failing === 13 ? UsualChangeReconstructor::class : \SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecordReconstructor::class;
        self::getContainer()->set($class, new $class(new FailingRecentTimesConnection($this->db())));
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-3 days'));
        $this->bus()->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR, reevaluateTimeIds: [$edited], invalidatedAt: new DateTimeImmutable(TestClock::FROZEN_NOW)));

        self::assertNull($this->shownColumns($timeId)[0]);
        self::assertSame($failing === 13, $this->sideRow($timeId, 'candidate', 12) !== false);
        self::assertFalse($this->sideRow($timeId, 'candidate', 13));
        self::assertFalse($this->sideRow($edited, 'candidate', 13));
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());

        $this->boot('v13');
        $this->backfill(recompute: false);
        self::assertSame(13, $this->shownColumns($timeId)[0]);
        self::assertNotFalse($this->sideRow($edited, 'candidate', 13));
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
    }

    /**
     * The fit is there and cannot be read: a failure too, never "v13 has nothing for this time" - a closed row would never be
     * made again.
     */
    public function testAnUnreadableFitClosesNoRow(): void
    {
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-3 days'));
        $this->db()->executeStatement("UPDATE prediction_model_fit SET parameters = jsonb_set(parameters, '{usual}', '[1]') WHERE model_version = 13");
        $this->backfill(recompute: false);

        self::assertNotFalse($this->sideRow($timeId, 'candidate', 12));
        self::assertFalse($this->sideRow($timeId, 'candidate', 13));
        self::assertNull($this->shownColumns($timeId)[0]);
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
    }

    /**
     * The same for a time that is added: with v13 shown it waits for the background, with v12 shown only the v13 row is missing.
     */
    #[TestWith(['v13', null])]
    #[TestWith(['v12', 12])]
    public function testAnUnreadableFitIsAFailureForAnAdd(string $shownModel, null|int $shown): void
    {
        $this->boot($shownModel);
        $this->db()->executeStatement("UPDATE prediction_model_fit SET parameters = jsonb_set(parameters, '{usual}', '[1]') WHERE model_version = 13");
        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');
        self::assertSame($shown, $this->shownColumns($timeId)[0]);
        self::assertFalse($this->sideRow($timeId, 'candidate', 13));
        self::assertNull($this->usualChange()->ofPlayer(PlayerFixture::PLAYER_REGULAR), 'A page shows v12');

        $this->storeUsualChangeFit(self::model());
        $this->boot($shownModel);
        $this->backfill(recompute: false);
        self::assertNotFalse($this->sideRow($timeId, 'candidate', 13));
        self::assertSame($shown ?? 13, $this->shownColumns($timeId)[0]);
    }

    /**
     * A solve stored as midnight of a day that has not begun in UTC (Auckland, Tokyo): the puzzle page and the lists count it
     * at once, as v7 and v12 do - the same numbers as once that midnight has passed on the same day.
     */
    public function testAPageCountsASolveDatedAfterNow(): void
    {
        $this->giveThePlayerAHistory();
        $puzzleId = PuzzleFixture::PUZZLE_1500_02;
        $v12 = new TimePredictionResult(2900, 2500, 3400, 0.0, true, range80LowSeconds: 2100, range80HighSeconds: 4000);
        $now = new DateTimeImmutable(TestClock::FROZEN_NOW);
        $timeId = $this->persistSoloTime($puzzleId, 1800, $now);
        $this->storeRepeat($timeId, 2300, 2400);
        $this->db()->executeStatement("UPDATE puzzle_solving_time SET tracked_at = tracked_at - INTERVAL '1 hour', finished_at = tracked_at - INTERVAL '1 hour' WHERE id = :id", ['id' => $timeId]);
        $numbers = function () use ($puzzleId, $v12): array {
            $this->resetReaders();

            return [
                $this->usualChange()->ofPlayer(PlayerFixture::PLAYER_REGULAR)?->apply($puzzleId, $v12, 3100),
                $this->usualChange()->ofPlayer(PlayerFixture::PLAYER_REGULAR, puzzleId: $puzzleId)?->apply($puzzleId, $v12, 3100),
            ];
        };
        $expected = $numbers();
        self::assertNotNull($expected[0]);
        self::assertEquals($expected[0], $expected[1]);

        $this->db()->executeStatement("UPDATE puzzle_solving_time SET finished_at = date_trunc('day', tracked_at) + INTERVAL '1 day' WHERE id = :id", ['id' => $timeId]);
        self::assertEquals($expected, $numbers());
    }

    /**
     * The recap of a time that still waits for the background computes what the background will store.
     */
    public function testTheRecapOfAPendingTimeIsWhatTheBackfillStores(): void
    {
        $this->giveThePlayerAHistory();
        $this->backfill(recompute: false);
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-3 days'));
        /** @var GetSolvingTimePrediction $recap */
        $recap = self::getContainer()->get(GetSolvingTimePrediction::class);
        $computed = $recap->resultForTime($timeId);
        self::assertNotNull($computed);
        $this->backfill(recompute: false);
        self::assertSame([13, 'reconstructed', $computed->predictedSeconds], $this->shownColumns($timeId));
    }

    /**
     * A list of every puzzle costs one statement more than at v12, not one per puzzle.
     */
    public function testTheListsCostOneStatementMore(): void
    {
        $count = function (string $model): int {
            $this->boot($model);
            $ids = $this->puzzleIds();
            /** @var GetPlayerPredictions $predictions */
            $predictions = self::getContainer()->get(GetPlayerPredictions::class);
            /** @var \Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder $holder */
            $holder = self::getContainer()->get('doctrine.debug_data_holder');
            $holder->reset();
            self::assertGreaterThan(3, count($predictions->forPuzzles(PlayerFixture::PLAYER_REGULAR, $ids)));
            $predictions->forPuzzles(PlayerFixture::PLAYER_REGULAR, array_slice($ids, 0, 3));

            /** @var list<array{sql: string}> $executed */
            $executed = $holder->getData()['default'] ?? [];

            return count($executed);
        };

        self::assertSame($count('v12') + 1, $count('v13'));
    }

    /**
     * The switch to v13 rewrites no stored shown prediction, and the calibration counts one row per time: the time's own
     * where it has a predictable one, else v12's whole rule.
     */
    public function testSwitchingRewritesNothingAndTheCalibrationCountsOneRow(): void
    {
        $this->boot('v12');
        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');
        $stored = $this->shownColumns($timeId);
        self::assertSame(12, $stored[0]);
        self::assertNotFalse($this->sideRow($timeId, 'candidate', 13), 'Side by side while v12 is shown');
        $this->boot('v13');
        $this->backfill(recompute: false);
        $this->backfill(recompute: true);
        self::assertSame($stored, $this->shownColumns($timeId));

        foreach ([13, 12, 11] as $version) {
            self::assertEquals([$version], $this->db()->fetchFirstColumn(
                "SELECT r.model_version FROM solving_time_prediction r WHERE r.time_id = :id AND r.predictor = 'candidate' AND r.predictable = true AND " . ShownPredictionModel::V13->shownRowsSql('r'),
                ['id' => $timeId],
            ));
            $this->db()->executeStatement('UPDATE solving_time_prediction SET predictable = false WHERE time_id = :id AND model_version = :version', ['id' => $timeId, 'version' => $version]);
        }
    }

    /**
     * Repeats of every gap over a year, and rows that must not count.
     */
    private function giveThePlayerAHistory(): void
    {
        $now = new DateTimeImmutable(TestClock::FROZEN_NOW);
        $solves = [[400, 4100, null], [390, 3300, 3900], [350, 3500, 3300], [260, 3700, 3200], [180, 3100, 3500], [172, 2700, 3000], [130, 2950, 2650], [60, 2900, 2600], [55, 2500, 2800], [45, 2450, 2600]];

        foreach ($solves as $index => [$daysAgo, $seconds, $v12]) {
            $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_1500_02, $seconds, $now->modify("-{$daysAgo} days"));

            if ($v12 !== null) {
                $this->storeRepeat($timeId, $v12, $v12 + 60 * ($index % 3) - 70);
            }
        }

        // A repeat v12 has no row of: no past repeat, but the puzzle's last solve
        $this->persistSoloTime(PuzzleFixture::PUZZLE_1500_02, 2450, $now->modify('-25 days'));

        foreach (['suspicious', 'unboxed'] as $index => $flag) {
            $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_1500_02, 300, $now->modify('-' . (20 + $index) . ' days'));
            $this->storeRepeat($timeId, 2500, 2600);
            $this->db()->executeStatement("UPDATE puzzle_solving_time SET {$flag} = true WHERE id = :id", ['id' => $timeId]);
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->resetReaders();
    }

    private function storeRepeat(string $timeId, int $v12, int $v7): void
    {
        foreach ([12 => $v12, 7 => $v7] as $version => $predicted) {
            $this->storeRow($timeId, $version, new TimePredictionResult($predicted, (int) ($predicted * 0.9), (int) ($predicted * 1.1), 0.0, true, range80LowSeconds: (int) ($predicted * 0.8), range80HighSeconds: (int) ($predicted * 1.2)));
        }
    }

    private function storeUsualChangeFit(UsualChangeModel $model): void
    {
        $this->db()->executeStatement("
            INSERT INTO prediction_model_fit (model_version, fitted_at, parameters) VALUES (13, '2020-01-01', CAST(:parameters AS jsonb))
            ON CONFLICT (model_version) DO UPDATE SET parameters = EXCLUDED.parameters
        ", ['parameters' => json_encode($model->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
    }

    private function usualChange(): GetPlayerUsualChange
    {
        return self::getContainer()->get(GetPlayerUsualChange::class);
    }
}
