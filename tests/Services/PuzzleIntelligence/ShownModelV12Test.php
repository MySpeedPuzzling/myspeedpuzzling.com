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
use SpeedPuzzling\Web\Query\GetPlayerOwnRecord;
use SpeedPuzzling\Web\Query\GetPlayerPredictions;
use SpeedPuzzling\Web\Query\GetSolvingTimePrediction;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\OwnRecordFitter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecordReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecordRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ReconstructionScopeProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OwnRecordInputs;
use SpeedPuzzling\Web\Value\OwnRecordModel;
use SpeedPuzzling\Web\Value\OwnRecordPart;
use SpeedPuzzling\Web\Value\OwnRecordRow;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolveMoment;

/**
 * The shown model switch at v12 (README "Candidate v12"): every test of v7 - v11 holds, on v11's repeats and v7's first
 * tries moved by the player's own record - both stored with version 12 next to the rows they are built on.
 *
 * About 40 s: the ~50 inherited tests are the point - v12 sits on top of every one of those paths, and each needs the fitted
 * models of setUp().
 */
final class ShownModelV12Test extends ShownModelV11Test
{
    protected const string MODEL = 'v12';

    /** One statement for the player's record, whatever the kind */
    protected const int REPEAT_PAGE_STATEMENTS = 6;
    protected const int FIRST_TRY_PAGE_STATEMENTS = 3;

    protected const int REPEAT_VERSION = ShownPredictionModel::OWN_RECORD_VERSION;
    protected const int FIRST_TRY_VERSION = ShownPredictionModel::OWN_RECORD_VERSION;

    private const string PAIR_RESULT = '2026-10-25 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->storeOwnRecordFit(self::model());
    }

    /**
     * Big terms: a miss, a break or a range read differently anywhere moves the numbers by seconds.
     */
    private static function model(): OwnRecordModel
    {
        return new OwnRecordModel(
            new OwnRecordPart([], ['intercept' => 0.07, 'record' => 0.31, 'size_record' => 0.23, 'away' => 0.17, 'returning' => 0.29], [1.02, 0.97, 1.03, 0.98]),
            new OwnRecordPart(['intercept' => 0.013, 'own' => 0.81, 'own_long' => 1.27, 'away' => 0.11], ['intercept' => -0.05, 'record' => 0.27, 'size_record' => 0.19, 'away' => 0.21, 'returning' => 0.33], [0.98, 1.01, 0.99, 1.04]),
        );
    }

    protected function withOwnRecord(TimePredictionResult $shown, string $puzzleId): TimePredictionResult
    {
        /** @var array{pieces_count: int, gap: null|int|string} $row */
        $row = $this->db()->fetchAssociative("
            SELECT pieces_count, (
                SELECT floor(EXTRACT(EPOCH FROM CAST(:now AS timestamp) - max(COALESCE(finished_at, tracked_at))) / 86400) FROM puzzle_solving_time
                WHERE player_id = :player AND puzzle_id = puzzle.id AND puzzling_type = 'solo' AND suspicious = false AND unboxed = false AND seconds_to_solve IS NOT NULL
            ) AS gap
            FROM puzzle WHERE id = :puzzle
        ", ['player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => $puzzleId, 'now' => TestClock::FROZEN_NOW]);
        $record = $this->ownRecord()->ofPlayer(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($record);
        $moved = $record->apply($shown, $row['pieces_count'], $shown->isPersonalized ? (int) $row['gap'] : null);
        self::assertNotNull($moved);
        self::assertNotEquals($shown, $moved, 'v12 moves every prediction here');

        return $moved;
    }

    public function testTheVersionsArePinnedEqual(): void
    {
        self::assertSame(new ReflectionClassConstant(CandidatePredictionCalculator::class, 'OWN_RECORD_VERSION')->getValue(), ShownPredictionModel::OWN_RECORD_VERSION);
        // The time verification's scan, the repeats' residuals and the edit's invalidation tell the candidate's shown
        // numbers from the statistical model's by this list
        self::assertContains(ShownPredictionModel::OWN_RECORD_VERSION, ShownPredictionModel::CANDIDATE_VERSIONS);
        self::assertContains(ShownPredictionModel::OWN_RECORD_VERSION, ShownPredictionModel::BREAK_COUNTING_VERSIONS);
        self::assertSame(12, ShownPredictionModel::V12->versionOf(true));
        self::assertSame(12, ShownPredictionModel::V12->versionOf(false));
        self::assertSame(ShownPredictionModel::V12, ShownPredictionModel::fromSetting('v12'));
        self::assertSame(ShownPredictionModel::V12, ShownPredictionModel::V12->effective(true, true, true, true, true, true));
        self::assertSame(ShownPredictionModel::V11, ShownPredictionModel::V12->effective(true, true, true, true, true, false));
        self::assertSame(ShownPredictionModel::V10, ShownPredictionModel::V12->effective(true, true, true, true, false, true), 'v12 moves v11: nothing without it');
        self::assertSame(ShownPredictionModel::V9, ShownPredictionModel::V12->effective(true, true, true, false, false, false));
        self::assertSame(ShownPredictionModel::V8, ShownPredictionModel::V12->effective(true, true, false, false, true, true));
        self::assertSame(ShownPredictionModel::V7, ShownPredictionModel::V12->effective(true, false, true, true, true, true));
        self::assertSame(ShownPredictionModel::V3, ShownPredictionModel::V12->effective(false));
        self::assertSame(ShownPredictionModel::V11, ShownPredictionModel::V11->effective(true, true, true, true, true, true), 'v12 is never shown at v11');
    }

    /**
     * One number everywhere: what an add stores, what the page shows as of the same moment, what the reconstruction makes
     * of the stored rows and what the daily fit reads - for a first try and for a repeat, with misses of both kinds, a solve
     * recorded later than it happened, a suspicious and an unboxed one, a team result, and a break from puzzling.
     */
    #[TestWith([PuzzleFixture::PUZZLE_1000_01, '2026-10-14 12:00:00'])]
    #[TestWith([PuzzleFixture::PUZZLE_500_02, '2026-10-14 12:00:00'])]
    #[TestWith([PuzzleFixture::PUZZLE_1000_01, '2026-12-30 12:00:00'])]
    #[TestWith([PuzzleFixture::PUZZLE_500_02, '2026-12-30 12:00:00'])]
    public function testTheLivePredictionTheReconstructionAndTheFitAgree(string $puzzleId, string $solvedAt): void
    {
        $this->giveThePlayerAHistory();
        $moment = new SolveMoment(new DateTimeImmutable($solvedAt), new DateTimeImmutable($solvedAt));
        $timeId = $this->persistSoloTime($puzzleId, 3000, $moment->solvedAt);
        // Known only after the solve: another at the same moment, and one solved before it but added the day after
        $this->storeMiss($this->persistSoloTime(PuzzleFixture::PUZZLE_500_03, 1500, $moment->solvedAt), 7, 5000);
        $late = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_04, 1500, $moment->solvedAt->modify('-1 day'));
        $this->db()->executeStatement("UPDATE puzzle_solving_time SET tracked_at = tracked_at + INTERVAL '2 days' WHERE id = :id", ['id' => $late]);
        $this->storeMiss($late, 7, 5000);

        $repeat = $puzzleId === PuzzleFixture::PUZZLE_500_02;
        $base = new TimePredictionResult(2900, 2500, 3400, 1.04, $repeat, range80LowSeconds: 2100, range80HighSeconds: 4000, kIndices: 9);
        $pieces = $repeat ? 500 : 1000;

        $live = $this->ownRecord()->ofSolve(PlayerFixture::PLAYER_REGULAR, $puzzleId, $pieces, $base, $moment, $timeId);
        self::assertNotNull($live);

        /** @var OwnRecordReconstructor $reconstructor */
        $reconstructor = self::getContainer()->get(OwnRecordReconstructor::class);
        self::assertEquals([$timeId => $live], $reconstructor->reconstruct(PlayerFixture::PLAYER_REGULAR, [$timeId => $base], self::model()));

        // The daily fit's own reading of the same row
        $this->storeRow($timeId, $repeat ? 11 : 7, $base);
        [$row, $inputs] = $this->fitInputs($timeId, $repeat, $moment);
        self::assertEquals($live, self::model()->part($repeat)->apply($base, $inputs, $row->gapDays));
        self::assertNotSame(0.0, $inputs->own, 'The misses are seen');
        self::assertNotSame(0.0, $inputs->record);

        if ($solvedAt > '2026-12-01') {
            self::assertSame(66, $inputs->awayDays, 'Since the pair result another player added');
            self::assertGreaterThan(0.5, $inputs->away);
        }
    }

    /**
     * One run that makes the rows of every version from nothing stores what a run that finds v7's and v11's already there
     * stores - the order of the runs does not change a number.
     */
    public function testOnePassFromNothingIsTheSameAsV11FirstAndThenV12(): void
    {
        $this->giveThePlayerAHistory();
        $now = new DateTimeImmutable(TestClock::FROZEN_NOW);
        $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2600, $now->modify('-3 days'));
        $this->persistSoloTime(PuzzleFixture::PUZZLE_500_05, 3900, $now->modify('-2 days'));
        $this->persistSoloTime(PuzzleFixture::PUZZLE_500_05, 2700, $now->modify('-1 day'));
        $rows = fn (): array => $this->db()->fetchAllAssociative("SELECT time_id, predictable, method, predicted_seconds, range50_low, range50_high, range80_low, range80_high FROM solving_time_prediction WHERE predictor = 'candidate' AND model_version = 12 ORDER BY time_id");
        $this->db()->executeStatement("DELETE FROM solving_time_prediction WHERE predictor = 'candidate'");

        $this->backfill(recompute: false);
        $atOnce = $rows();
        self::assertGreaterThan(5, count($atOnce));
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());

        $this->db()->executeStatement("DELETE FROM solving_time_prediction WHERE predictor = 'candidate' AND model_version = 12");
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        $this->backfill(recompute: false);
        self::assertSame($atOnce, $rows());
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());

        // A newer fit: the recompute makes the reconstructed ones again, a live one never
        $live = $this->addSoloTime(PuzzleFixture::PUZZLE_1000_01, '01:10:00');
        $stored = $this->sideRow($live, 'candidate', 12);
        self::assertNotFalse($stored);
        self::assertSame('live', $stored['source']);
        $this->storeOwnRecordFit(new OwnRecordModel(self::model()->firstTry, new OwnRecordPart(['intercept' => 0.4], ['intercept' => 0.0], [1.0, 1.0, 1.0, 1.0])));
        $this->db()->executeStatement('UPDATE prediction_model_fit SET fitted_at = ' . TestClock::SQL_NOW . ' WHERE model_version = 12');
        $this->backfill(recompute: true);
        self::assertNotSame($atOnce, array_values(array_filter($rows(), static fn (array $row): bool => $row['time_id'] !== $live)));
        self::assertSame($stored, $this->sideRow($live, 'candidate', 12));
    }

    /**
     * v7's first try and v11's repeat keep their own rows and their own numbers next to v12's; an unboxed solve has none
     * and shows v7's, labelled 7.
     */
    public function testV12StandsNextToTheRowsItIsBuiltOn(): void
    {
        $firstTry = $this->addSoloTime(PuzzleFixture::PUZZLE_500_05, '00:41:00');
        $repeat = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');

        foreach ([[$firstTry, 7, 'statistical'], [$repeat, 11, 'personal']] as [$timeId, $base, $method]) {
            self::assertSame($method, ((array) $this->sideRow($timeId, 'candidate', $base))['method'] ?? null);
            self::assertSame($method, ((array) $this->sideRow($timeId, 'candidate', 12))['method'] ?? null);
            self::assertSame(12, $this->shownColumns($timeId)[0]);
        }

        // A first try's centre stays v7's, its ranges do not
        $ranges = fn (int $version): array|false => $this->db()->fetchAssociative('SELECT range80_low, range80_high FROM solving_time_prediction WHERE time_id = :id AND model_version = :version', ['id' => $firstTry, 'version' => $version]);
        $centres = [$this->sideRow($firstTry, 'candidate', 7), $this->sideRow($firstTry, 'candidate', 12)];
        self::assertNotFalse($centres[0]);
        self::assertNotFalse($centres[1]);
        self::assertSame($centres[0]['predicted_seconds'], $centres[1]['predicted_seconds']);
        self::assertNotSame($ranges(7), $ranges(12));

        $unboxed = Uuid::uuid7();
        $this->bus()->dispatch(new AddPuzzleSolvingTime($unboxed, PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_500_04, null, '00:41:00', null, null, [], null, false, true));
        self::assertSame(7, $this->shownColumns($unboxed->toString())[0]);
        self::assertFalse($this->sideRow($unboxed->toString(), 'candidate', 12));
        $this->backfill(recompute: false);
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending(), 'Nothing lists it for a v12 row');
    }

    /**
     * Before v12's own first fit - and when the candidate's fit loses what v12 is built on - v11 is shown, nothing lists or
     * writes v12 rows.
     */
    #[TestWith(["DELETE FROM prediction_model_fit WHERE model_version = 12", 11])]
    #[TestWith(["UPDATE prediction_model_fit SET parameters = parameters - 'repeat_refinement' WHERE model_version = 7", 10])]
    public function testWithoutItsFitV11IsShown(string $sql, int $shown): void
    {
        $this->db()->executeStatement($sql);
        $this->resetReaders();
        /** @var PredictionModelParametersProvider $provider */
        $provider = self::getContainer()->get(PredictionModelParametersProvider::class);
        self::assertNull($provider->ownRecordFittedAt());
        self::assertNull($provider->ownRecord());
        self::assertNull($this->ownRecord()->ofPlayer(PlayerFixture::PLAYER_REGULAR));
        /** @var ReconstructionScopeProvider $scopes */
        $scopes = self::getContainer()->get(ReconstructionScopeProvider::class);
        self::assertSame('v' . $shown, $scopes->current()->shown->value);

        self::assertSame($shown, $this->shownColumns($this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00'))[0]);
        self::assertSame(7, $this->shownColumns($this->addSoloTime(PuzzleFixture::PUZZLE_500_05, '00:41:00'))[0]);
        $this->backfill(recompute: false);
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        self::assertSame(0, $this->db()->fetchOne('SELECT count(*) FROM solving_time_prediction WHERE model_version = 12'));
    }

    /**
     * v12's statement fails in the database: with v11 shown the time, its shown prediction and every row up to v11's stay
     * and one warning says so; with v12 shown the time waits for the background - never v11's number for good. The same for
     * a time added today and a back-dated one, and the next backfill writes the row.
     */
    #[TestWith(['v11', false, 11])]
    #[TestWith(['v12', false, null])]
    #[TestWith(['v11', true, 11])]
    #[TestWith(['v12', true, null])]
    public function testAFailingV12CostsOnlyItsRow(string $shownModel, bool $backDated, null|int $shown): void
    {
        $this->boot($shownModel);
        self::getContainer()->set(GetPlayerOwnRecord::class, new GetPlayerOwnRecord(new FailingRecentTimesConnection($this->db(), failOn: 'fetchAssociative'), self::getContainer()->get(ClockInterface::class)));
        $logs = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($logs);
        $timeId = Uuid::uuid7();
        $this->bus()->dispatch(new AddPuzzleSolvingTime($timeId, PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_500_02, null, '00:39:00', null, null, [], $backDated ? TestClock::now()->modify('-3 days')->setTime(0, 0) : null, false, false));
        $timeId = $timeId->toString();

        self::assertSame(2340, $this->db()->fetchOne('SELECT seconds_to_solve FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
        self::assertSame($shown, $this->shownColumns($timeId)[0]);
        self::assertSame($shown !== null, $this->sideRow($timeId, 'candidate', 11) !== false);
        self::assertFalse($this->sideRow($timeId, 'candidate', 12));
        $warnings = array_values(array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_contains($record->message, 'Could not compute the')));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('v12', $warnings[0]->message);
        self::assertInstanceOf(DriverException::class, $warnings[0]->context['exception'] ?? null);

        if ($shown === null) {
            /** @var GetSolvingTimePrediction $recap */
            $recap = self::getContainer()->get(GetSolvingTimePrediction::class);
            // A request of its own has no transaction to abort - the test's has
            $this->db()->executeStatement('SAVEPOINT recap');

            try {
                self::assertNull($recap->resultForTime($timeId), 'The recap right after the add stays up and shows no prediction');
            } finally {
                $this->db()->executeStatement('ROLLBACK TO SAVEPOINT recap');
            }
        }

        $this->boot($shownModel);
        $this->backfill(recompute: false);
        self::assertNotFalse($this->sideRow($timeId, 'candidate', 12));
        self::assertSame($shown ?? 12, $this->shownColumns($timeId)[0]);
    }

    /**
     * v12 fails in the reconstruction: one warning, v7's - v11's rows are written, nothing is closed, a shown v12 stays
     * pending - and an obsolete row of an edited time goes, so the next run makes it again.
     */
    public function testAFailingV12ReconstructionIsTriedAgain(): void
    {
        $edited = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2500, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-4 days'));
        $this->backfill(recompute: false);
        self::assertNotFalse($this->sideRow($edited, 'candidate', 12));

        $this->boot('v12');
        $container = self::getContainer();
        $container->set(OwnRecordReconstructor::class, new OwnRecordReconstructor(new FailingRecentTimesConnection($this->db())));
        $logs = new TestHandler();
        $container->get('logger')->pushHandler($logs);
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-3 days'));
        $this->bus()->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR, reevaluateTimeIds: [$edited], invalidatedAt: new DateTimeImmutable(TestClock::FROZEN_NOW)));

        self::assertNull($this->shownColumns($timeId)[0]);
        self::assertNotFalse($this->sideRow($timeId, 'candidate', 11));
        self::assertFalse($this->sideRow($timeId, 'candidate', 12));
        self::assertFalse($this->sideRow($edited, 'candidate', 12));
        self::assertCount(1, array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_contains($record->message, 'Could not reconstruct the v12')));
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());

        $this->boot('v12');
        $this->backfill(recompute: false);
        self::assertSame(12, $this->shownColumns($timeId)[0]);
        self::assertNotFalse($this->sideRow($edited, 'candidate', 12));
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
    }

    /**
     * The fit is there and cannot be read: that is a failure too, never "v12 has nothing for this time" - a closed row would
     * never be made again.
     */
    public function testAnUnreadableFitClosesNoRow(): void
    {
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-3 days'));
        $this->db()->executeStatement("UPDATE prediction_model_fit SET parameters = jsonb_set(parameters, '{repeat,calibration}', '[1]') WHERE model_version = 12");
        $this->boot('v12');
        $this->backfill(recompute: false);

        self::assertNotFalse($this->sideRow($timeId, 'candidate', 11));
        self::assertFalse($this->sideRow($timeId, 'candidate', 12));
        self::assertNull($this->shownColumns($timeId)[0]);
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());

        $this->storeOwnRecordFit(self::model());
        $this->boot('v12');
        $this->backfill(recompute: false);
        self::assertSame(12, $this->shownColumns($timeId)[0]);
    }

    /**
     * The recap of a time that still waits for the background computes what the background will store (the player's other
     * rows are there already).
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
        self::assertSame([12, 'reconstructed', $computed->predictedSeconds], $this->shownColumns($timeId));
    }

    /**
     * A list of every puzzle costs one statement more than at v11, not one per puzzle.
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

        self::assertSame($count('v11') + 1, $count('v12'));
    }

    /**
     * The switch to v12 (and back) rewrites no stored shown prediction, whatever runs after it.
     */
    public function testSwitchingToV12RewritesNoStoredPrediction(): void
    {
        $this->boot('v11');
        $stored = [];

        foreach ([$this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00'), $this->addSoloTime(PuzzleFixture::PUZZLE_500_05, '00:41:00')] as $timeId) {
            $stored[$timeId] = $this->shownColumns($timeId);
            self::assertNotFalse($this->sideRow($timeId, 'candidate', 12), 'Side by side while v11 is shown');
        }

        self::assertSame([11, 7], array_column($stored, 0));
        $this->boot('v12');
        $this->backfill(recompute: false);
        $this->backfill(recompute: true);

        foreach ($stored as $timeId => $columns) {
            self::assertSame($columns, $this->shownColumns($timeId));
        }
    }

    /**
     * The calibration's rows of v12: a time's own row where it has a predictable one, else v11's whole rule.
     */
    public function testTheCalibrationCountsOneV12RowPerTime(): void
    {
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-2 days'));
        $this->backfill(recompute: false);
        $counted = fn (): array => $this->db()->fetchFirstColumn(
            "SELECT r.model_version FROM solving_time_prediction r WHERE r.time_id = :id AND r.predictor = 'candidate' AND r.predictable = true AND " . ShownPredictionModel::V12->shownRowsSql('r'),
            ['id' => $timeId],
        );

        foreach ([12, 11, 10, 9, 8, 7] as $version) {
            self::assertEquals([$version], $counted());
            $this->db()->executeStatement('UPDATE solving_time_prediction SET predictable = false WHERE time_id = :id AND model_version = :version', ['id' => $timeId, 'version' => $version]);
        }
    }

    /**
     * Misses of both kinds over half a year with a break from puzzling in them, and rows that must not count.
     */
    private function giveThePlayerAHistory(): void
    {
        $now = new DateTimeImmutable(TestClock::FROZEN_NOW);

        foreach ([[210, 2600, 7], [205, 1900, 7], [120, 3900, 11], [90, 2100, 11], [44, 2950, 11], [30, 1700, 7]] as $index => [$daysAgo, $seconds, $version]) {
            $puzzle = $version === 11 ? PuzzleFixture::PUZZLE_1500_02 : [PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_300][$index % 3];
            $this->storeMiss($this->persistSoloTime($puzzle, $seconds, $now->modify("-{$daysAgo} days")), $version, 2500 + 40 * $index);
        }

        $suspicious = $this->persistSoloTime(PuzzleFixture::PUZZLE_1500_02, 300, $now->modify('-20 days'));
        $this->storeMiss($suspicious, 11, 2500);
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => $suspicious]);
        $unboxed = $this->persistSoloTime(PuzzleFixture::PUZZLE_300, 400, $now->modify('-19 days'));
        $this->storeMiss($unboxed, 7, 2500);
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET unboxed = true WHERE id = :id', ['id' => $unboxed]);
        // An old solve recorded months later: the player was here that day
        $forgotten = $this->persistSoloTime(PuzzleFixture::PUZZLE_300, 1600, $now->modify('-400 days'));
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET tracked_at = :recorded WHERE id = :id', ['id' => $forgotten, 'recorded' => $now->modify('-160 days')->format('Y-m-d H:i:s')]);
        // A pair result another player added, in the middle of what would be a break from puzzling: both ways of asking who
        // took part (the fit's and the live one's) must see it
        $this->db()->executeStatement("
            INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type, team)
            SELECT gen_uuid_v7(), :other, :puzzle, 3000, moment, moment, true, false, false, false, 2, 'duo',
                json_build_object('team_id', NULL, 'puzzlers', json_build_array(json_build_object('player_id', CAST(:other AS text), 'player_name', NULL), json_build_object('player_id', CAST(:player AS text), 'player_name', NULL)))
            FROM (SELECT CAST(:moment AS timestamp) AS moment) one
        ", ['other' => PlayerFixture::PLAYER_WITH_STRIPE, 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_300, 'moment' => self::PAIR_RESULT]);
        // No range, "not predictable": no miss of 0
        $this->persistSoloTime(PuzzleFixture::PUZZLE_300, 1500, $now->modify('-18 days'));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->resetReaders();
    }

    private function storeMiss(string $timeId, int $version, int $predicted): void
    {
        $this->storeRow($timeId, $version, new TimePredictionResult($predicted, (int) ($predicted * 0.86), (int) ($predicted * 1.17), 1.0, $version === 11, range80LowSeconds: (int) ($predicted * 0.74), range80HighSeconds: (int) ($predicted * 1.36), kIndices: 8));
    }

    private function storeRow(string $timeId, int $version, TimePredictionResult $result): void
    {
        $this->db()->executeStatement("DELETE FROM solving_time_prediction WHERE time_id = :id AND predictor = 'candidate' AND model_version = :version", ['id' => $timeId, 'version' => $version]);
        $this->db()->executeStatement("
            INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, predictable, predicted_seconds, range50_low, range50_high, range80_low, range80_high, method, k_indices, difficulty_used, source, computed_at)
            VALUES (:row, :id, 'candidate', :version, true, :predicted, :low50, :high50, :low80, :high80, :method, :solvers, :difficulty, 'reconstructed', '2020-01-01')
        ", [
            'row' => Uuid::uuid7()->toString(),
            'id' => $timeId,
            'version' => $version,
            'predicted' => $result->predictedSeconds,
            'low50' => $result->rangeLowSeconds,
            'high50' => $result->rangeHighSeconds,
            'low80' => $result->range80LowSeconds,
            'high80' => $result->range80HighSeconds,
            'method' => $result->isPersonalized ? 'personal' : 'statistical',
            'solvers' => $result->kIndices,
            'difficulty' => $result->difficultyForPlayer,
        ]);
    }

    private function storeOwnRecordFit(OwnRecordModel $model): void
    {
        $this->db()->executeStatement("
            INSERT INTO prediction_model_fit (model_version, fitted_at, parameters) VALUES (12, '2020-01-01', CAST(:parameters AS jsonb))
            ON CONFLICT (model_version) DO UPDATE SET parameters = EXCLUDED.parameters
        ", ['parameters' => json_encode($model->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
    }

    /**
     * @return array{0: OwnRecordRow, 1: OwnRecordInputs}
     */
    private function fitInputs(string $timeId, bool $repeat, SolveMoment $moment): array
    {
        /** @var OwnRecordRecalculator $recalculator */
        $recalculator = self::getContainer()->get(OwnRecordRecalculator::class);

        foreach (OwnRecordFitter::withInputs($recalculator->rows($repeat), $recalculator->activity()) as [$row, $inputs]) {
            if ($row->player === PlayerFixture::PLAYER_REGULAR && $row->seconds === 3000 && (int) $row->solved === $moment->solvedAt->getTimestamp()) {
                return [$row, $inputs];
            }
        }

        self::fail("The fit reads {$timeId}");
    }

    private function ownRecord(): GetPlayerOwnRecord
    {
        return self::getContainer()->get(GetPlayerOwnRecord::class);
    }
}
