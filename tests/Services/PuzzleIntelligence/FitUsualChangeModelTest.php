<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Exceptions\UsualChangeFitRejected;
use SpeedPuzzling\Web\Message\FitUsualChangeModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\UsualChangeFitter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\UsualChangeModel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * v13's daily step: after v12's fit, on the stored predictions, and never at anything else's cost (README
 * "Candidate v13").
 */
final class FitUsualChangeModelTest extends KernelTestCase
{
    use FitsThePredictionModel;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * Enough stored repeats of v12 and v7 in every gap group: one row of its own; v12's rows missing: nothing is written and
     * the last fit stays. The cut's evaluation runs on the same rows.
     */
    public function testItFitsTheStoredPredictions(): void
    {
        $this->useRecalculator($this->db());
        $this->storeRepeats();
        $this->db()->executeStatement('UPDATE solving_time_prediction SET model_version = 99 WHERE model_version = 12');
        self::assertNull($this->fit(), 'v12 rows are not filled in yet');
        self::assertFalse($this->db()->fetchOne('SELECT 1 FROM prediction_model_fit WHERE model_version = 13'));

        $this->db()->executeStatement('UPDATE solving_time_prediction SET model_version = 12 WHERE model_version = 99');
        $fitted = $this->fit();
        self::assertInstanceOf(UsualChangeModel::class, $fitted);
        /** @var string $stored */
        $stored = $this->db()->fetchOne('SELECT parameters FROM prediction_model_fit WHERE model_version = 13');
        self::assertEquals($fitted, UsualChangeModel::fromArray((array) json_decode($stored, true)));

        /** @var UsualChangeRecalculator $recalculator */
        $recalculator = self::getContainer()->get(UsualChangeRecalculator::class);
        $groups = array_column($recalculator->evaluate(new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-40 days'), null), 'n', 'group');
        self::assertArrayHasKey('all', $groups);
        self::assertArrayHasKey('later_60', $groups);

        // A tenth of the repeats without v12's row: the fill is not done
        $this->db()->executeStatement("DELETE FROM solving_time_prediction WHERE model_version = 12 AND predicted_seconds % 10 = 0");
        self::assertNull($this->fit());
        self::assertSame($stored, $this->db()->fetchOne('SELECT parameters FROM prediction_model_fit WHERE model_version = 13'), 'The last fit stays');
    }

    /**
     * v13's step fails in the database, or its fit cannot be right (here v12 is three times too slow): the command still
     * succeeds, the candidate's fit is stored, yesterday's v13 stays, one warning carries the reason.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAFailureOrAnUnsoundFitCostsNothingElse(bool $fails): void
    {
        $container = self::getContainer();
        $container->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        $this->fitPredictionModel();
        $this->db()->executeStatement('DELETE FROM prediction_model_fit WHERE model_version = 7');
        $this->db()->executeStatement("INSERT INTO prediction_model_fit (model_version, fitted_at, parameters) VALUES (13, '2020-01-01', '{\"yesterday\": 1}')");

        if ($fails) {
            $this->useRecalculator(new FailingRecentTimesConnection($this->db(), failOn: 'fetchAssociative'));
        } else {
            $this->useRecalculator($this->db());
            $this->storeRepeats(v12Factor: 3.0);
        }

        $logs = new TestHandler();
        $container->get('logger')->pushHandler($logs);

        $command = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('myspeedpuzzling:fit-candidate-prediction-model'));
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('FAILED (logged)', $command->getDisplay());

        self::assertSame(1, $this->db()->fetchOne('SELECT count(*) FROM prediction_model_fit WHERE model_version = 7'));
        self::assertSame('{"yesterday": 1}', $this->db()->fetchOne('SELECT parameters FROM prediction_model_fit WHERE model_version = 13'));
        $warnings = array_values(array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_contains($record->message, 'Could not fit the v13')));
        self::assertCount(1, $warnings);
        $exception = $warnings[0]->context['exception'] ?? null;
        self::assertInstanceOf(\Throwable::class, $exception);
        $cause = $exception instanceof HandlerFailedException ? $exception->getPrevious() : $exception;
        self::assertInstanceOf($fails ? DriverException::class : UsualChangeFitRejected::class, $cause);
    }

    /**
     * Eight players, each with 12 puzzles solved up to 16 times over the last 500 days - every 10, 40 or 80 days, now faster,
     * now slower - and v12's and v7's prediction of every repeat, which expect too little of both - of some players more than of others.
     */
    private function storeRepeats(float $v12Factor = 1.0): void
    {
        $this->db()->executeStatement("
            WITH solves AS (
                INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)
                SELECT gen_uuid_v7(), player.id, puzzle.id, CAST(9000 * exp(0.2 * sin(player.place * 7 + puzzle.place * 3 + n)) AS int), moment, moment, true, false, false, false, 1, 'solo'
                FROM (SELECT id, row_number() OVER (ORDER BY id) AS place FROM player ORDER BY id LIMIT 8) player
                CROSS JOIN (SELECT id, row_number() OVER (ORDER BY id) AS place FROM puzzle ORDER BY id LIMIT 12) puzzle
                CROSS JOIN generate_series(0, 15) n
                CROSS JOIN LATERAL (SELECT (ARRAY[10, 40, 80])[1 + puzzle.place % 3] AS gap) g
                CROSS JOIN LATERAL (SELECT CAST(:now AS timestamp) - INTERVAL '500 days' + (n * gap + puzzle.place) * INTERVAL '1 day' + player.place * INTERVAL '1 hour' AS moment) m
                WHERE n * gap + puzzle.place < 499
                RETURNING id, player_id, puzzle_id, seconds_to_solve, tracked_at
            ), repeats AS (
                SELECT id, seconds_to_solve, EXTRACT(EPOCH FROM tracked_at) / 86400 AS day, 0.2 * (dense_rank() OVER (ORDER BY player_id) % 4) AS share, LAG(seconds_to_solve) OVER (PARTITION BY player_id, puzzle_id ORDER BY tracked_at) AS last_seconds FROM solves
            )
            INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, predictable, predicted_seconds, range50_low, range50_high, range80_low, range80_high, method, source, computed_at)
            SELECT gen_uuid_v7(), id, 'candidate', version, true, predicted, predicted * 0.95, predicted * 1.05, predicted * 0.9, predicted * 1.1, 'personal', 'reconstructed', :now
            FROM repeats
            CROSS JOIN LATERAL (SELECT 7 AS version, CAST(power(seconds_to_solve, 0.5) * power(last_seconds, 0.5) * exp(0.05 * cos(day * 7)) AS int) AS predicted UNION ALL SELECT 12, CAST(power(seconds_to_solve, 1 - share) * power(last_seconds, share) * exp(0.05 * sin(day * 13)) * CAST(:factor AS float) AS int)) prediction
            WHERE last_seconds IS NOT NULL
        ", ['now' => TestClock::FROZEN_NOW, 'factor' => $v12Factor]);
    }

    /**
     * The real one asks for 500 repeats in every gap group; a few dozen show the same here.
     */
    private function useRecalculator(Connection $connection): void
    {
        self::getContainer()->set(UsualChangeRecalculator::class, new UsualChangeRecalculator($connection, new UsualChangeFitter(minimumRows: 10)));
    }

    private function fit(): null|UsualChangeModel
    {
        /** @var MessageBusInterface $bus */
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $result = $bus->dispatch(new FitUsualChangeModel())->last(HandledStamp::class)?->getResult();
        self::assertTrue($result === null || $result instanceof UsualChangeModel);

        return $result;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
