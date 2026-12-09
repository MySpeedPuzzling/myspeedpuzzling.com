<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use SpeedPuzzling\Web\MessageHandler\BackfillFeedEventsHandler;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Home's feed in tests (docs/features/home-feed/phase-2-feed.md): fresh copies of the given players' finished solo
 * results tracked within the last hours of TestClock, then the log written by the backfill for those two days - the
 * same handler production runs.
 */
trait HomeFeedSeeding
{
    /**
     * @param list<string> $playerIds
     */
    private static function seedHomeFeed(ContainerInterface $container, array $playerIds): void
    {
        $database = $container->get(Connection::class);

        foreach ($playerIds as $index => $playerId) {
            $database->executeStatement(
                'CREATE TEMP TABLE IF NOT EXISTS feed_seed AS SELECT * FROM puzzle_solving_time WITH NO DATA',
            );
            $database->executeStatement('TRUNCATE feed_seed');
            $database->executeStatement(
                "INSERT INTO feed_seed SELECT * FROM puzzle_solving_time
                WHERE player_id = :playerId AND pieces_placed IS NULL AND relay_result_id IS NULL AND seconds_to_solve IS NOT NULL
                    AND (created_via IS NULL OR created_via NOT IN ('event_import', 'spreadsheet_import'))
                ORDER BY tracked_at DESC LIMIT 2",
                ['playerId' => $playerId],
            );
            $database->executeStatement(
                'UPDATE feed_seed SET id = gen_uuid_v7(), tracked_at = ' . TestClock::SQL_NOW . " - make_interval(mins => :minutes), finished_at = NULL, suspicious = false, competition_id = NULL, competition_round_id = NULL, competition_series_id = NULL",
                ['minutes' => 30 + $index * 50],
            );
            $database->executeStatement('INSERT INTO puzzle_solving_time SELECT * FROM feed_seed');
        }

        $handler = $container->get(BackfillFeedEventsHandler::class);
        $handler(new BackfillFeedEvents(TestClock::now()->format('Y-m-d')));
        $handler(new BackfillFeedEvents(TestClock::now()->modify('-1 day')->format('Y-m-d')));
    }
}
