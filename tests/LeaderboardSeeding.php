<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\TeamComposition;

/**
 * Seeds a puzzle leaderboard longer than PuzzleTimes::DEFAULT_LIMIT - the fixtures have
 * at most five solvers per puzzle. Plain SQL on purpose: persisting the entities would
 * dispatch a PuzzleSolved event (statistics, notifications, insights) for every row.
 * DAMA rolls the rows back with the test.
 */
trait LeaderboardSeeding
{
    /**
     * One solo time per new player; solver n (1-based) solves in $firstSeconds + n * $secondsBetween
     * seconds, so on a puzzle without other times solver n ranks n-th. The times were finished a day ago.
     *
     * @return list<string> the new players' ids, fastest first
     */
    protected function seedSoloSolvers(
        string $puzzleId,
        int $count,
        int $firstSeconds = 5000,
        bool $firstAttempt = false,
        int $secondsBetween = 1,
        null|string $country = null,
    ): array {
        $now = TestClock::SQL_NOW;

        $database = self::getContainer()->get(Connection::class);

        $database->executeStatement(
            <<<SQL
INSERT INTO player (id, code, name, registered_at, country)
SELECT gen_random_uuid(), 'leaderboard' || n, 'Leaderboard Solver ' || n, {$now} - INTERVAL '1 year', :country
FROM generate_series(1, :count) AS n
SQL,
            ['count' => $count, 'country' => $country],
            ['count' => ParameterType::INTEGER],
        );

        $database->executeStatement(
            <<<SQL
INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt)
SELECT gen_random_uuid(), player.id, :puzzleId, :firstSeconds + n * :secondsBetween, {$now} - INTERVAL '1 day', {$now} - INTERVAL '1 day', true, :firstAttempt
FROM generate_series(1, :count) AS n
INNER JOIN player ON player.code = 'leaderboard' || n
SQL,
            [
                'puzzleId' => $puzzleId,
                'count' => $count,
                'firstSeconds' => $firstSeconds,
                'secondsBetween' => $secondsBetween,
                'firstAttempt' => $firstAttempt,
            ],
            [
                'count' => ParameterType::INTEGER,
                'firstSeconds' => ParameterType::INTEGER,
                'secondsBetween' => ParameterType::INTEGER,
                'firstAttempt' => ParameterType::BOOLEAN,
            ],
        );

        /** @var list<string> $playerIds */
        $playerIds = $database->fetchFirstColumn(
            <<<SQL
SELECT player.id
FROM generate_series(1, :count) AS n
INNER JOIN player ON player.code = 'leaderboard' || n
ORDER BY n
SQL,
            ['count' => $count],
            ['count' => ParameterType::INTEGER],
        );

        return $playerIds;
    }

    /**
     * $count pairs of new players, one pair time each on $puzzleId: pair n (1-based) solves in $firstSeconds + n seconds,
     * finished a day ago - each pair a `puzzling_team` of its two members with the `team` snapshot, as a saved pair is
     *
     * @return list<string> the pairs' team ids, fastest first
     */
    protected function seedPairs(string $puzzleId, int $count, int $firstSeconds = 5000): array
    {
        $now = TestClock::SQL_NOW;
        $database = self::getContainer()->get(Connection::class);
        $teamIds = [];

        for ($n = 1; $n <= $count; $n++) {
            $members = [];
            foreach (['a', 'b'] as $letter) {
                $id = Uuid::uuid7()->toString();
                $database->executeStatement(
                    "INSERT INTO player (id, code, name, registered_at) VALUES (:id, :code, :name, {$now} - INTERVAL '1 year')",
                    ['id' => $id, 'code' => 'leaderpair' . $n . $letter, 'name' => 'Leaderboard Pair ' . $n . strtoupper($letter)],
                );
                $members[] = ['player_id' => $id, 'player_name' => 'Leaderboard Pair ' . $n . strtoupper($letter)];
            }

            $teamId = Uuid::uuid7()->toString();
            $database->executeStatement(
                "INSERT INTO puzzling_team (id, composition_key, size, created_at) VALUES (:id, :key, 2, {$now})",
                ['id' => $teamId, 'key' => TeamComposition::keyFromMemberKeys(array_map(static fn (array $member): string => strtolower($member['player_id']), $members))],
            );
            foreach ($members as $position => $member) {
                $database->executeStatement(
                    'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, position) VALUES (:id, :team, :key, :player, :position)',
                    ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'key' => strtolower($member['player_id']), 'player' => $member['player_id'], 'position' => $position],
                    ['position' => ParameterType::INTEGER],
                );
            }

            $database->executeStatement(
                <<<SQL
INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, team, puzzling_team_id, puzzling_type, puzzlers_count)
VALUES (:id, :tracker, :puzzleId, :seconds, {$now} - INTERVAL '1 day', {$now} - INTERVAL '1 day', true, false, :team, :teamId, 'duo', 2)
SQL,
                [
                    'id' => Uuid::uuid7()->toString(),
                    'tracker' => $members[0]['player_id'],
                    'puzzleId' => $puzzleId,
                    'seconds' => $firstSeconds + $n,
                    'team' => json_encode(['team_id' => null, 'puzzlers' => $members], JSON_THROW_ON_ERROR),
                    'teamId' => $teamId,
                ],
                ['seconds' => ParameterType::INTEGER],
            );
            $teamIds[] = $teamId;
        }

        return $teamIds;
    }

    /**
     * A solo time of an existing player - finished two days ago, so it leads any seeded solver with the same time
     */
    protected function seedSoloTime(string $puzzleId, string $playerId, int $seconds, bool $firstAttempt = false): void
    {
        $now = TestClock::SQL_NOW;

        self::getContainer()->get(Connection::class)->executeStatement(
            <<<SQL
INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt)
VALUES (gen_random_uuid(), :playerId, :puzzleId, :seconds, {$now} - INTERVAL '2 days', {$now} - INTERVAL '2 days', true, :firstAttempt)
SQL,
            ['playerId' => $playerId, 'puzzleId' => $puzzleId, 'seconds' => $seconds, 'firstAttempt' => $firstAttempt],
            ['seconds' => ParameterType::INTEGER, 'firstAttempt' => ParameterType::BOOLEAN],
        );
    }
}
