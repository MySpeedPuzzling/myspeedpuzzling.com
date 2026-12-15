<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapPredictionCards;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Good to see you back after about 4 months! Our prediction is a little less sure this time." is said only when both halves
 * are true: the player gave no sign here for that long, and that made this range wider (prediction-feel.md 11b).
 */
final class PuzzlingBreakOnTheCardTest extends KernelTestCase
{
    use StoresAnOwnRecordPrediction;

    private const string TIME = PuzzleSolvingTimeFixture::TIME_42;
    private const string EARLIER = '018d0006-0000-0000-0000-0000000009aa';

    /**
     * @param null|string $sql what is different from a player back after four months
     */
    #[DataProvider('cases')]
    public function testTheBreakIsSaidOnlyWhenItIsTrue(null|int $months, null|string $sql = null, int $high80 = 7300, float $awayWidth = 0.17): void
    {
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM puzzle_solving_time other USING puzzle_solving_time this_time WHERE this_time.id = :id AND other.player_id = this_time.player_id AND other.id <> this_time.id', ['id' => self::TIME]);
        $database->executeStatement("UPDATE puzzle_solving_time SET finished_at = tracked_at, prediction_model_version = :version WHERE id = :id", ['id' => self::TIME, 'version' => ShownPredictionModel::OWN_RECORD_VERSION]);
        $this->addResult(self::EARLIER, "INTERVAL '125 days'", "INTERVAL '125 days'");
        self::storeOwnRecordPrediction($database, self::TIME, $high80, $awayWidth);

        match ($sql) {
            null => null,
            // A new member logs a solve of 2023, then today's; a forgotten one is added today
            'old solve recorded today' => $this->addResult('018d0006-0000-0000-0000-0000000009ab', "INTERVAL '3 years'", "INTERVAL '1 minute'"),
            'old solve recorded 20 days ago' => $this->addResult('018d0006-0000-0000-0000-0000000009ab', "INTERVAL '3 years'", "INTERVAL '20 days'"),
            'old solve recorded 60 days ago' => $this->addResult('018d0006-0000-0000-0000-0000000009ab', "INTERVAL '3 years'", "INTERVAL '60 days'"),
            'recorded after this one' => $this->addResult('018d0006-0000-0000-0000-0000000009ab', "INTERVAL '20 days'", "INTERVAL '-1 day'"),
            default => $database->executeStatement($sql, str_contains($sql, ':earlier') ? ['earlier' => self::EARLIER] : ['id' => self::TIME]),
        };

        $solve = self::getContainer()->get(GetPlayerSolvedPuzzles::class)->byTimeId(self::TIME);
        $card = self::getContainer()->get(RecapPredictionCards::class)->forSolve(
            $solve,
            new TimePredictionResult(6300, 6000, 6600, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 6100, range80LowSeconds: 5700, range80HighSeconds: $high80),
            full: true,
            withNextTry: false,
        );

        self::assertNotNull($card);
        self::assertSame($months, $card->away?->count());
    }

    /**
     * @return iterable<string, array{0: null|int, 1?: null|string, 2?: int, 3?: float}>
     */
    public static function cases(): iterable
    {
        yield 'back after four months' => [4];
        yield 'a new member logs an old solve, then today\'s' => [null, 'old solve recorded today'];
        yield 'an old solve recorded within the last 30 days' => [null, 'old solve recorded 20 days ago'];
        yield 'an old solve recorded two months ago: since then' => [2, 'old solve recorded 60 days ago'];
        yield 'what was recorded later was not known' => [4, 'recorded after this one'];
        yield 'a forgotten solve added now, months after it' => [null, "UPDATE puzzle_solving_time SET finished_at = tracked_at - INTERVAL '40 days' WHERE id = :id"];
        yield 'an earlier result known to its month counts to the end of it' => [3, "UPDATE puzzle_solving_time SET finished_at = date_trunc('month', finished_at), tracked_at = date_trunc('month', finished_at), finished_at_precision = 'month' WHERE id = :earlier"];
        yield 'one known to its year may be any day of it' => [null, "UPDATE puzzle_solving_time SET finished_at = date_trunc('year', finished_at), finished_at_precision = 'year' WHERE id = :earlier"];
        yield 'the break hardly widened the range' => [null, null, 7300, 0.02];
        yield 'a steady player: narrower than without their record all the same' => [null, null, 7100];
    }

    private function addResult(string $id, string $solvedAgo, string $recordedAgo): void
    {
        self::getContainer()->get(Connection::class)->executeStatement("
            INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)
            SELECT '{$id}', player_id, puzzle_id, 6100, tracked_at - {$recordedAgo}, tracked_at - {$solvedAgo}, true, false, false, false, 1, 'solo'
            FROM puzzle_solving_time WHERE id = :id
        ", ['id' => self::TIME]);
    }
}
