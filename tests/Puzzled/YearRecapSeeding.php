<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Puzzled;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\TestClock;

/**
 * Made-up players and results for the "Puzzled" tests, written with plain SQL (fast, and every column is under the
 * test's control - suspicious, imported, precision, team snapshots). DAMA rolls everything back with the test.
 */
readonly final class YearRecapSeeding
{
    public static function player(
        Connection $database,
        string $code,
        bool $private = false,
        bool $streakOptedOut = false,
        bool $rankingOptedOut = false,
        null|string $name = null,
    ): string {
        $id = Uuid::uuid7()->toString();

        $database->executeStatement(
            'INSERT INTO player (id, registered_at, code, name, is_private, streak_opted_out, ranking_opted_out)
            VALUES (:id, ' . TestClock::SQL_NOW . ', :code, :name, :private, :streak, :ranking)',
            [
                'id' => $id,
                'code' => $code,
                'name' => $name ?? ucfirst($code),
                'private' => $private,
                'streak' => $streakOptedOut,
                'ranking' => $rankingOptedOut,
            ],
            ['private' => ParameterType::BOOLEAN, 'streak' => ParameterType::BOOLEAN, 'ranking' => ParameterType::BOOLEAN],
        );

        return $id;
    }

    /**
     * @param null|list<null|string> $team registered member ids (null = a guest) - the tracker is put in front
     * @param null|string $precision 'month' / 'year' for a result known only that exactly
     */
    public static function result(
        Connection $database,
        null|string $playerId,
        string $puzzleId,
        string $finishedAt,
        null|int $seconds = 3600,
        null|array $team = null,
        bool $suspicious = false,
        bool $firstAttempt = false,
        bool $unboxed = false,
        null|int $piecesPlaced = null,
        null|string $competitionId = null,
        null|string $createdVia = null,
        null|string $precision = null,
    ): string {
        $id = Uuid::uuid7()->toString();
        $teamJson = null;
        $puzzlers = 1;

        if ($team !== null) {
            $members = $playerId === null ? $team : [$playerId, ...$team];
            $teamJson = json_encode([
                'team_id' => null,
                'puzzlers' => array_map(
                    static fn (null|string $member): array => $member === null
                        ? ['player_id' => null, 'player_name' => 'Guest']
                        : ['player_id' => $member, 'player_name' => null],
                    $members,
                ),
            ], JSON_THROW_ON_ERROR);
            $puzzlers = count($members);
        }

        $database->executeStatement(
            'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, team,
                suspicious, first_attempt, unboxed, pieces_placed, seconds_spent, competition_id, created_via, finished_at_precision,
                puzzlers_count, puzzling_type)
            VALUES (:id, :playerId, :puzzleId, :seconds, :finishedAt, :finishedAt, false, :team,
                :suspicious, :firstAttempt, :unboxed, :piecesPlaced, :secondsSpent, :competitionId, :createdVia, :precision,
                :puzzlers, :type)',
            [
                'id' => $id,
                'playerId' => $playerId,
                'puzzleId' => $puzzleId,
                'seconds' => $piecesPlaced === null ? $seconds : null,
                'finishedAt' => $finishedAt,
                'team' => $teamJson,
                'suspicious' => $suspicious,
                'firstAttempt' => $firstAttempt,
                'unboxed' => $unboxed,
                'piecesPlaced' => $piecesPlaced,
                'secondsSpent' => $piecesPlaced === null ? null : $seconds,
                'competitionId' => $competitionId,
                'createdVia' => $createdVia,
                'precision' => $precision,
                'puzzlers' => $puzzlers,
                'type' => match (true) {
                    $puzzlers === 1 => 'solo',
                    $puzzlers === 2 => 'duo',
                    default => 'team',
                },
            ],
            [
                'suspicious' => ParameterType::BOOLEAN,
                'firstAttempt' => ParameterType::BOOLEAN,
                'unboxed' => ParameterType::BOOLEAN,
                'seconds' => ParameterType::INTEGER,
                'piecesPlaced' => ParameterType::INTEGER,
                'secondsSpent' => ParameterType::INTEGER,
                'puzzlers' => ParameterType::INTEGER,
            ],
        );

        return $id;
    }

    /**
     * @param list<array{hex: string, share: float, family: string}> $palette
     * @param array<string, float> $families
     */
    public static function colours(Connection $database, string $puzzleId, array $palette, array $families): void
    {
        $database->executeStatement(
            "INSERT INTO puzzle_image_analysis (id, puzzle_id, analyzer, analyzer_version, image_fingerprint, result, received_at)
            VALUES (:id, :puzzleId, 'colors', 'test-1', 'fingerprint', :result, " . TestClock::SQL_NOW . ')',
            [
                'id' => Uuid::uuid7()->toString(),
                'puzzleId' => $puzzleId,
                'result' => json_encode(['palette' => $palette, 'families' => $families], JSON_THROW_ON_ERROR),
            ],
        );
    }

    public static function tag(Connection $database, string $puzzleId, string $tagKey, bool $uncertain = false): void
    {
        $database->executeStatement(
            "INSERT INTO puzzle_tag (puzzle_id, tag_key, score, uncertain, source, updated_at)
            VALUES (:puzzleId, :tagKey, 0.9, :uncertain, 'analysis', " . TestClock::SQL_NOW . ')',
            ['puzzleId' => $puzzleId, 'tagKey' => $tagKey, 'uncertain' => $uncertain],
            ['uncertain' => ParameterType::BOOLEAN],
        );
    }

    /**
     * A puzzle of its own (brand, pieces) for tests that need more than the fixtures' few
     */
    public static function puzzle(Connection $database, int $pieces, string $manufacturerId, string $name = 'Recap test puzzle'): string
    {
        $id = Uuid::uuid7()->toString();

        $database->executeStatement(
            'INSERT INTO puzzle (id, name, pieces_count, approved, is_available, manufacturer_id)
            VALUES (:id, :name, :pieces, true, true, :manufacturerId)',
            ['id' => $id, 'name' => $name, 'pieces' => $pieces, 'manufacturerId' => $manufacturerId],
            ['pieces' => ParameterType::INTEGER],
        );

        return $id;
    }

    /**
     * A value deep in a stored payload (tests read the arrays the facts queries return)
     */
    public static function at(mixed $data, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (is_array($data) === false || array_key_exists($key, $data) === false) {
                return null;
            }

            $data = $data[$key];
        }

        return $data;
    }
}
