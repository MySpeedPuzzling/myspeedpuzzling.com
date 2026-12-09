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

        self::backfillHomeFeed($container);
    }

    /**
     * The log of TestClock's today and yesterday, as the backfill writes it (idempotent)
     */
    private static function backfillHomeFeed(ContainerInterface $container): void
    {
        $handler = $container->get(BackfillFeedEventsHandler::class);
        $handler(new BackfillFeedEvents(TestClock::now()->format('Y-m-d')));
        $handler(new BackfillFeedEvents(TestClock::now()->modify('-1 day')->format('Y-m-d')));
    }

    /**
     * One finished result typed in through the form, `$minutesAgo` before TestClock: a copy of any finished solo
     * fixture result with the given player, puzzle and time - solo, or the pair/team `$members` (player ids, the
     * tracker first) with the tracker as `player_id`. No feed row yet (backfillHomeFeed()).
     *
     * @param list<string> $members
     */
    private static function insertFeedTime(ContainerInterface $container, string $playerId, string $puzzleId, int $seconds, int $minutesAgo, array $members = []): string
    {
        $database = $container->get(Connection::class);
        $id = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $team = null;

        if ($members !== []) {
            $puzzlers = [];

            foreach ($members as $memberId) {
                /** @var array{name: null|string, code: string} $member */
                $member = $database->fetchAssociative('SELECT name, code FROM player WHERE id = :id', ['id' => $memberId]);
                $puzzlers[] = ['player_id' => $memberId, 'player_name' => $member['name'], 'player_code' => $member['code'], 'player_country' => null, 'is_private' => false];
            }

            $team = json_encode(['team_id' => null, 'puzzlers' => $puzzlers], JSON_THROW_ON_ERROR);
        }

        $database->executeStatement('CREATE TEMP TABLE IF NOT EXISTS feed_time_seed AS SELECT * FROM puzzle_solving_time WITH NO DATA');
        $database->executeStatement('TRUNCATE feed_time_seed');
        $database->executeStatement(
            "INSERT INTO feed_time_seed SELECT * FROM puzzle_solving_time
            WHERE puzzling_type = 'solo' AND team IS NULL AND seconds_to_solve IS NOT NULL AND pieces_placed IS NULL AND relay_result_id IS NULL
            ORDER BY id LIMIT 1",
        );
        $database->executeStatement(
            'UPDATE feed_time_seed SET id = :id, player_id = :player, puzzle_id = :puzzle, seconds_to_solve = :seconds,
                tracked_at = ' . TestClock::SQL_NOW . " - make_interval(mins => :minutes), finished_at = NULL, suspicious = false,
                competition_id = NULL, competition_round_id = NULL, competition_series_id = NULL, puzzling_team_id = NULL,
                first_attempt = false, unboxed = false, created_via = 'form', finished_puzzle_photo = NULL,
                team = CAST(:team AS JSON), puzzling_type = :type, puzzlers_count = :count",
            [
                'id' => $id,
                'player' => $playerId,
                'puzzle' => $puzzleId,
                'seconds' => $seconds,
                'minutes' => $minutesAgo,
                'team' => $team,
                'type' => $members === [] ? 'solo' : (count($members) === 2 ? 'duo' : 'team'),
                'count' => max(1, count($members)),
            ],
        );
        $database->executeStatement('INSERT INTO puzzle_solving_time SELECT * FROM feed_time_seed');

        return $id;
    }
}
