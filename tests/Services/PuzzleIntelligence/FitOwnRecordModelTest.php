<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use SpeedPuzzling\Web\Message\FitOwnRecordModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecordRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OwnRecordModel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * v12's daily step: after the candidate's fit, on the stored predictions, and never at anything else's cost (README
 * "Candidate v12").
 */
final class FitOwnRecordModelTest extends KernelTestCase
{
    use FitsThePredictionModel;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * Enough stored first tries and repeats: one row of its own with both parts; too few repeats: nothing is written and the
     * last fit stays. The cut's evaluation runs on the same rows.
     */
    public function testItFitsTheStoredPredictions(): void
    {
        $this->storePredictions(7, 'statistical', 700);
        self::assertNull($this->fit(), 'v11 rows are not filled in yet');
        self::assertFalse($this->db()->fetchOne('SELECT 1 FROM prediction_model_fit WHERE model_version = 12'));

        $this->storePredictions(11, 'personal', 1400);
        $fitted = $this->fit();
        self::assertInstanceOf(OwnRecordModel::class, $fitted);
        self::assertSame([], $fitted->firstTry->centre, "A first try's centre stays");
        self::assertArrayHasKey('own', $fitted->repeat->centre);
        /** @var string $stored */
        $stored = $this->db()->fetchOne('SELECT parameters FROM prediction_model_fit WHERE model_version = 12');
        self::assertEquals($fitted, OwnRecordModel::fromArray((array) json_decode($stored, true)));

        $this->storePredictions(7, 'personal', 200);
        self::assertNull($this->fit(), 'Many rows, but 200 of the 200 repeats still wait for v11: the fill is not done');
        $this->db()->executeStatement('DELETE FROM solving_time_prediction WHERE model_version = 11');
        self::assertNull($this->fit());
        self::assertSame($stored, $this->db()->fetchOne('SELECT parameters FROM prediction_model_fit WHERE model_version = 12'), 'The last fit stays');

        /** @var OwnRecordRecalculator $recalculator */
        $recalculator = self::getContainer()->get(OwnRecordRecalculator::class);
        $rows = $recalculator->evaluate(new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-10 days'), null);
        self::assertContains('v12', array_column($rows, 'model'));
        self::assertContains('without v12_record', array_column($rows, 'model'));
        self::assertNotContains('without v12_own', array_column($rows, 'model'), 'No centre to switch off on a first try');
    }

    /**
     * v12's step fails in the database: the command still succeeds, the candidate's fit is stored, yesterday's v12 stays, one
     * warning carries the exception.
     */
    public function testAFailureCostsNothingElse(): void
    {
        $container = self::getContainer();
        $container->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        $this->fitPredictionModel();
        $this->db()->executeStatement("DELETE FROM prediction_model_fit WHERE model_version = 7");
        $this->db()->executeStatement("INSERT INTO prediction_model_fit (model_version, fitted_at, parameters) VALUES (12, '2020-01-01', '{\"yesterday\": 1}')");
        $container->set(OwnRecordRecalculator::class, new OwnRecordRecalculator(new FailingRecentTimesConnection($this->db())));
        $logs = new TestHandler();
        $container->get('logger')->pushHandler($logs);

        $command = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('myspeedpuzzling:fit-candidate-prediction-model'));
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('FAILED (logged)', $command->getDisplay());

        self::assertSame(1, $this->db()->fetchOne('SELECT count(*) FROM prediction_model_fit WHERE model_version = 7'));
        self::assertSame('{"yesterday": 1}', $this->db()->fetchOne('SELECT parameters FROM prediction_model_fit WHERE model_version = 12'));
        $warnings = array_values(array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_contains($record->message, 'Could not fit the v12')));
        self::assertCount(1, $warnings);
        $exception = $warnings[0]->context['exception'] ?? null;
        self::assertInstanceOf(\Throwable::class, $exception);
        self::assertInstanceOf(DriverException::class, $exception instanceof DriverException ? $exception : $exception->getPrevious());
    }

    /**
     * A fit that cannot be right (here the stored ranges are far too narrow for what happened): nothing is written, the last
     * fit stays, and one warning says why.
     */
    public function testAnUnsoundFitNeverReplacesTheLastOne(): void
    {
        self::getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        $this->fitPredictionModel();
        $this->storePredictions(7, 'statistical', 700);
        $this->storePredictions(11, 'personal', 1400);
        // One end a hair from the centre: its constant leaves any sane bound
        $this->db()->executeStatement("UPDATE solving_time_prediction SET range50_high = 3001 WHERE predictor = 'candidate' AND model_version = 11");
        $this->db()->executeStatement("INSERT INTO prediction_model_fit (model_version, fitted_at, parameters) VALUES (12, '2020-01-01', '{\"yesterday\": 1}')");
        $logs = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($logs);

        $command = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('myspeedpuzzling:fit-candidate-prediction-model'));
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('FAILED (logged)', $command->getDisplay());
        self::assertSame('{"yesterday": 1}', $this->db()->fetchOne('SELECT parameters FROM prediction_model_fit WHERE model_version = 12'));
        $warnings = array_values(array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_contains($record->message, 'Could not fit the v12')));
        self::assertCount(1, $warnings);
        $exception = $warnings[0]->context['exception'] ?? null;
        self::assertInstanceOf(\Throwable::class, $exception);
        self::assertStringContainsString('repeats: calibration', $exception->getMessage());
    }

    /**
     * Boxed solo solves of the last 100 days by three players on every puzzle, each with its base prediction - the misses
     * spread as the stored ranges say (a Laplace distribution over evenly spread numbers), as real ones do
     */
    private function storePredictions(int $version, string $method, int $count): void
    {
        $this->db()->executeStatement("
            WITH solves AS (
                INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)
                SELECT gen_uuid_v7(), (ARRAY(SELECT id FROM player ORDER BY id LIMIT 3))[1 + n % 3], (ARRAY(SELECT id FROM puzzle ORDER BY id LIMIT 12))[1 + n % 12],
                    CAST(3000 * exp(0.02 * (n % 3 - 1) - 0.17 * sign(u - 0.5) * ln(1 - 2 * abs(u - 0.5))) AS int), moment, moment, true, false, false, false, 1, 'solo'
                FROM (SELECT n, n * 0.6180339887 - floor(n * 0.6180339887) AS u, CAST(:now AS timestamp) - n * INTERVAL '100 minutes' AS moment FROM generate_series(1, :count) n) series
                RETURNING id
            )
            INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, predictable, predicted_seconds, range50_low, range50_high, range80_low, range80_high, method, k_indices, difficulty_used, source, computed_at)
            SELECT gen_uuid_v7(), id, 'candidate', :version, true, 3000, 2650, 3400, 2300, 3900, :method, 12, 1.0, 'reconstructed', :now FROM solves
        ", ['now' => TestClock::FROZEN_NOW, 'count' => $count, 'version' => $version, 'method' => $method]);
    }

    private function fit(): null|OwnRecordModel
    {
        /** @var MessageBusInterface $bus */
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $result = $bus->dispatch(new FitOwnRecordModel())->last(HandledStamp::class)?->getResult();
        self::assertTrue($result === null || $result instanceof OwnRecordModel);

        return $result;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
