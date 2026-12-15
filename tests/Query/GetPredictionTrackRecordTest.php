<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetPredictionTrackRecord;
use SpeedPuzzling\Web\Results\PredictionTrackRecord;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which solves are on the dots of the recap card's "Why?" (docs/features/insights/prediction-feel.md, decision 14).
 */
final class GetPredictionTrackRecordTest extends KernelTestCase
{
    use SeedsPredictedSolves;

    private Connection $database;

    private GetPredictionTrackRecord $query;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->query = self::getContainer()->get(GetPredictionTrackRecord::class);
    }

    public function testTheLastLivePredictionsUpToTheSolve(): void
    {
        self::predictTime42($this->database, seconds: 7000, predicted: 7100);

        foreach (range(1, 9) as $days) {
            self::copyTime42($this->database, $days);
        }

        $record = $this->query->asOfTime(PuzzleSolvingTimeFixture::TIME_42);
        self::assertSame(10, $record?->count());
        self::assertSame(10, $record->inside);
        self::assertTrue($record->dots[9]->current);

        // None of these belongs on it: a prediction without a range, our later reconstruction, a time waiting for verification, unboxed, a pair's time, one
        // solved after this solve, another player's
        foreach (
            [
            [9, ['predicted_range_low_seconds' => null]],
            [10, ['prediction_source' => 'reconstructed']],
            [11, ['suspicious' => true]],
            [12, ['unboxed' => true]],
            [13, ['puzzling_type' => 'duo']],
            [-1, []],
            [14, ['player_id' => PlayerFixture::PLAYER_REGULAR]],
            ] as [$days, $with]
        ) {
            self::copyTime42($this->database, $days, $with);
        }

        self::assertSame(10, $this->query->asOfTime(PuzzleSolvingTimeFixture::TIME_42)?->count());

        foreach (range(20, 50) as $days) {
            self::copyTime42($this->database, $days);
        }

        self::assertSame(PredictionTrackRecord::LAST, $this->query->asOfTime(PuzzleSolvingTimeFixture::TIME_42)?->count());
    }

    public function testASolveWithoutALivePredictionHasNone(): void
    {
        self::predictTime42($this->database, seconds: 7000, predicted: 7100);

        foreach (range(1, 12) as $days) {
            self::copyTime42($this->database, $days);
        }

        $this->database->executeStatement("UPDATE puzzle_solving_time SET prediction_source = 'reconstructed' WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_42]);

        self::assertNull($this->query->asOfTime(PuzzleSolvingTimeFixture::TIME_42));
        self::assertNull($this->query->asOfTime('019f0000-0000-7000-8000-000000000000'));
    }
}
