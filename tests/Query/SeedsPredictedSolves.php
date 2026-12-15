<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;

/**
 * TIME_42 with a live prediction and copies of it on other days - for the dots of the recap card's "Why?"
 */
trait SeedsPredictedSolves
{
    private static function predictTime42(Connection $database, int $seconds, int $predicted): void
    {
        $database->executeStatement(
            "UPDATE puzzle_solving_time SET seconds_to_solve = :seconds, predicted_seconds = :predicted, predicted_range_low_seconds = :predicted::int - 300, predicted_range_high_seconds = :predicted::int + 300, predicted_range80_low_seconds = :predicted::int - 600, predicted_range80_high_seconds = :predicted::int + 600, prediction_source = 'live', predictable = true WHERE id = :id",
            ['seconds' => $seconds, 'predicted' => $predicted, 'id' => PuzzleSolvingTimeFixture::TIME_42],
        );
    }

    /**
     * @param array<string, null|bool|int|string> $with
     */
    private static function copyTime42(Connection $database, int $daysBefore, array $with = []): void
    {
        $database->executeStatement(
            <<<'SQL'
            INSERT INTO puzzle_solving_time
            SELECT (jsonb_populate_record(t, jsonb_build_object(
                'id', gen_uuid_v7(),
                'first_attempt', false,
                'tracked_at', t.tracked_at - make_interval(days => :days::int),
                'finished_at', COALESCE(t.finished_at, t.tracked_at) - make_interval(days => :days::int)
            ) || :with::jsonb)).*
            FROM puzzle_solving_time t
            WHERE t.id = :id
            SQL,
            ['id' => PuzzleSolvingTimeFixture::TIME_42, 'days' => $daysBefore, 'with' => json_encode($with, flags: JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)],
        );
    }
}
