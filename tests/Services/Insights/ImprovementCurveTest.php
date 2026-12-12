<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Insights;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\Insights\InsightsPuzzleRef;
use SpeedPuzzling\Web\Results\Insights\PaceHistoryRow;
use SpeedPuzzling\Web\Results\Insights\QualifyingFirstTry;
use SpeedPuzzling\Web\Services\Insights\ImprovementCurve;
use SpeedPuzzling\Web\Tests\InsightsPaceSeeding;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The improvement curve from the pace history (docs/features/insights/computation.md §4c.5).
 */
final class ImprovementCurveTest extends KernelTestCase
{
    use InsightsPaceSeeding;

    public function testCurveJumpsPlateauAndTheTypicalCurve(): void
    {
        $start = new DateTimeImmutable('2025-01-01 10:00:00');
        $rows = [];
        $pace = 4000;

        // 5..15: a 5 % jump at 8 and a 4 % one at 12, small steps otherwise; two rows on the same day at 9
        for ($count = 5; $count <= 15; $count++) {
            $step = match ($count) {
                5 => null,
                8 => log(0.95),
                12 => log(0.96),
                default => log(0.995),
            };
            $pace = $step === null ? $pace : (int) round($pace * exp($step));
            $day = $count === 10 ? 9 : $count;
            $rows[] = $this->row(500, $start->modify("+{$day} days"), $pace, $count, $step);
        }

        // Then 25 first tries over 90 days within ±1 % of the last pace: a plateau
        $flat = $pace;

        // @phpstan-ignore assign.redundant (the plateau's numbering starts at 16 - said here, not left to the loop above)
        for ($count = 16; $count <= 40; $count++) {
            $rows[] = $this->row(500, $start->modify('+' . (20 + ($count - 16) * 4) . ' days'), $flat + ($count % 2 === 0 ? 10 : -10), $count, 0.0);
        }

        $rows[] = $this->row(1000, $start, 9000, 5, null);

        $curve = ImprovementCurve::fromRows($rows);

        self::assertCount(2, $curve->sizes);
        $size = $curve->sizes[0];
        self::assertSame(500, $size->piecesCount);
        self::assertSame(4000, $size->firstPaceSeconds);
        self::assertSame(40, $size->firstTries);
        self::assertCount(count($rows) - 2, $size->points, 'One point per day');
        self::assertSame(2, $size->jumpsCount);
        self::assertSame(35, $size->stepsCount);
        self::assertEqualsWithDelta(-0.05, $size->biggestJumps[0]->change, 1e-12);
        self::assertSame(8, (int) $size->biggestJumps[0]->date->diff($start)->days);
        self::assertEqualsWithDelta(-0.04, $size->biggestJumps[1]->change, 1e-12);
        self::assertNull($size->biggestJumps[0]->puzzle, 'A secret puzzle is not shown');
        self::assertNotNull($size->biggestJumps[1]->puzzle);

        self::assertNotNull($size->plateau);
        self::assertGreaterThanOrEqual(25, $size->plateau->firstTries);

        // Typical: −4.5 % at 25, −7.6 % at 50; 40 lies between (log-linear)
        self::assertSame(-0.045, ImprovementCurve::typicalChange(25));
        self::assertEqualsWithDelta(-0.045 + (log(40) - log(25)) / (log(50) - log(25)) * (-0.031), $size->typicalChange, 1e-12);
        self::assertNull(ImprovementCurve::typicalChange(301));
        self::assertSame([5, 25], array_map(static fn ($point): int => $point->firstTries, $size->typicalCurve));
        self::assertSame(4000, $size->typicalCurve[0]->paceSeconds);

        self::assertSame(1000, $curve->sizes[1]->piecesCount);
        self::assertSame([], $curve->sizes[1]->typicalCurve, 'Typical curve at 500 pieces only');
    }

    public function testNoPlateauWhileImproving(): void
    {
        $start = new DateTimeImmutable('2025-01-01');
        $rows = [];

        for ($count = 5; $count <= 60; $count++) {
            $rows[] = $this->row(500, $start->modify('+' . ($count * 3) . ' days'), (int) round(4000 * 0.995 ** $count), $count, $count === 5 ? null : log(0.995));
        }

        self::assertNull(ImprovementCurve::fromRows($rows)->sizes[0]->plateau);
    }

    public function testThePaceOnAPuzzleOfAverageDifficulty(): void
    {
        // Five easy first tries, then hard ones: the pace rises although every time is the same on an average puzzle
        $start = new DateTimeImmutable('2025-01-01 10:00:00');
        $firstTries = [];
        $rows = [];

        for ($count = 1; $count <= 20; $count++) {
            $easy = $count <= 5;
            $at = $start->modify("+{$count} days");
            $firstTries[] = new QualifyingFirstTry(500, $at, $easy ? 3200 : 5000, $easy ? 0.8 : 1.25);

            if ($count >= 5) {
                $rows[] = $this->row(500, $at, $count <= 10 ? 3200 : 5000, $count, $count === 5 ? null : 0.0);
            }
        }

        // A first try on a puzzle not rated yet has no difficulty to take out: left out of this line only
        $firstTries[] = new QualifyingFirstTry(500, $start->modify('+21 days'), 9000, null);
        $rows[] = $this->row(500, $start->modify('+21 days'), 5000, 21, 0.0);

        $median = static function (array $solves, DateTimeImmutable $at): int {
            $seconds = array_column($solves, 'seconds');
            sort($seconds);

            return $seconds[intdiv(count($seconds), 2)];
        };

        $size = ImprovementCurve::fromRows($rows, $firstTries, $median)->sizes[0];

        self::assertSame(17, count($size->averagePuzzlePoints), 'every first try from the 5th, fewer than the cap');
        self::assertSame(5, $size->averagePuzzlePoints[0]->firstTries);
        self::assertSame(21, $size->averagePuzzlePoints[16]->firstTries);
        foreach ($size->averagePuzzlePoints as $point) {
            self::assertSame(4000, $point->paceSeconds);
        }
        self::assertEqualsWithDelta(0.0, $size->averagePuzzleChange, 1e-12);

        // The typical newcomer starts from the first pace on an average puzzle, not from the easy first few
        self::assertTrue($size->typicalFromAveragePuzzle);
        self::assertSame(4000, $size->typicalCurve[0]->paceSeconds);

        // Without the line (free players, no first tries): as before
        $plain = ImprovementCurve::fromRows($rows)->sizes[0];
        self::assertSame([], $plain->averagePuzzlePoints);
        self::assertNull($plain->averagePuzzleChange);
        self::assertFalse($plain->typicalFromAveragePuzzle);
        self::assertSame(3200, $plain->typicalCurve[0]->paceSeconds);
    }

    public function testTheAveragePuzzleLineHasAtMostSixtyPoints(): void
    {
        $start = new DateTimeImmutable('2024-01-01 10:00:00');
        $firstTries = [];

        for ($count = 1; $count <= 500; $count++) {
            $firstTries[] = new QualifyingFirstTry(500, $start->modify("+{$count} hours"), 3000, 1.0);
        }

        $calls = 0;
        $points = ImprovementCurve::averagePuzzlePoints($firstTries, static function (array $solves) use (&$calls): int {
            $calls++;

            return 3000;
        });

        self::assertCount(ImprovementCurve::AVERAGE_PUZZLE_MAX_POINTS, $points);
        self::assertSame(ImprovementCurve::AVERAGE_PUZZLE_MAX_POINTS, $calls);
        self::assertSame(5, $points[0]->firstTries);
        self::assertSame(500, $points[count($points) - 1]->firstTries);
    }

    public function testOneStatementFromThePaceHistory(): void
    {
        self::bootKernel();
        $now = TestClock::now()->modify('today 12:00:00');
        self::getContainer()->set(ClockInterface::class, new MockClock($now));

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $player = Uuid::uuid7()->toString();
        $connection->executeStatement("INSERT INTO player (id, code, name, registered_at) VALUES (:id, 'curve', 'Curve', " . TestClock::SQL_NOW . ")", ['id' => $player]);

        $this->paceRow($connection, $player, 500, $now->modify('-100 days'), 4000, 5);
        $this->paceRow($connection, $player, 500, $now->modify('-90 days'), 3800, 6, log(0.95));

        /** @var DebugDataHolder $holder */
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();

        /** @var ImprovementCurve $builder */
        $builder = self::getContainer()->get(ImprovementCurve::class);
        $curve = $builder->build($player);

        $queries = $holder->getData()['default'] ?? [];
        self::assertCount(1, is_array($queries) ? $queries : []);
        self::assertSame(1, $curve->sizes[0]->jumpsCount);
        self::assertSame('Pace puzzle', $curve->sizes[0]->biggestJumps[0]->puzzle?->name);

        // With the "on an average puzzle" line (members): one more statement, the qualifying first tries
        $holder->reset();
        $builder->build($player, withAveragePuzzle: true);
        $queries = $holder->getData()['default'] ?? [];
        self::assertCount(2, is_array($queries) ? $queries : []);
    }

    private function row(int $piecesCount, DateTimeImmutable $at, int $pace, int $count, null|float $step): PaceHistoryRow
    {
        return new PaceHistoryRow(
            piecesCount: $piecesCount,
            validFrom: $at,
            baselineSeconds: $pace,
            qualifyingCount: $count,
            step: $step,
            timeId: 'time-' . $piecesCount . '-' . $count,
            solveSeconds: $pace,
            puzzle: $count === 8 ? null : new InsightsPuzzleRef('puzzle-' . $count, 'Puzzle ' . $count, null, null, $piecesCount),
        );
    }
}
