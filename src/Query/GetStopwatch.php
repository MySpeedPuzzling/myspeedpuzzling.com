<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Results\JoinedStopwatch;
use SpeedPuzzling\Web\Results\StopwatchDetail;
use SpeedPuzzling\Web\Services\StopwatchJoinRules;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;

readonly final class GetStopwatch
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * With $ofPlayerId: only that player's stopwatch - a page shows a stopwatch to its owner alone (its name, puzzle and
     * time are theirs), anybody else's id answers as not found
     *
     * @throws StopwatchNotFound
     */
    public function byId(string $stopwatchId, null|string $ofPlayerId = null): StopwatchDetail
    {
        if (Uuid::isValid($stopwatchId) === false || ($ofPlayerId !== null && Uuid::isValid($ofPlayerId) === false)) {
            throw new StopwatchNotFound();
        }

        $ofPlayer = $ofPlayerId !== null ? 'AND stopwatch.player_id = :ofPlayerId' : '';

        $query = <<<SQL
SELECT
  stopwatch.id AS stopwatch_id, status,
  stopwatch.puzzle_id AS puzzle_id,
  puzzle.name AS puzzle_name,
  CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
  puzzle.pieces_count AS puzzle_pieces_count,
  manufacturer.name AS manufacturer_name,
  stopwatch.name AS stopwatch_name,
  stopwatch.kind,
  SUM(
    (EXTRACT(EPOCH FROM (lap->>'end')::timestamp - (lap->>'start')::timestamp))
  ) AS total_seconds,
  (laps->0->>'start')::timestamp AS first_start_time,
  jsonb_array_length(laps::jsonb) AS lap_count,
  (laps->(jsonb_array_length(laps::jsonb) - 1)->>'start')::timestamp AS last_start_time,
  (laps->(jsonb_array_length(laps::jsonb) - 1)->>'end')::timestamp AS last_end_time,
  -- A prepared one gets its id when it is made
  uuid_extract_timestamp(stopwatch.id) AT TIME ZONE 'UTC' AS prepared_at,
  -- Only a clock with a common start is anybody's own in a stopwatch of several (Stopwatch::hasCommonStart())
  CASE
    WHEN stopwatch.kind = :each THEN stopwatch.id
    WHEN stopwatch.countdown_seconds > 0 THEN (SELECT person.stopwatch_id FROM stopwatch_person person WHERE person.own_stopwatch_id = stopwatch.id AND person.joined_at IS NOT NULL AND person.gone_at IS NULL)
  END AS party_id,
  CASE
    WHEN stopwatch.countdown_seconds > 0 THEN (SELECT person.id FROM stopwatch_person person WHERE person.own_stopwatch_id = stopwatch.id AND person.joined_at IS NOT NULL AND person.gone_at IS NULL)
  END AS party_person_id
FROM
  stopwatch
  LEFT JOIN puzzle ON puzzle.id = stopwatch.puzzle_id
  LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
  -- One that never ran has no lap, and is there all the same
  LEFT JOIN LATERAL JSONB_ARRAY_ELEMENTS(laps::jsonb) AS lap ON true
WHERE
    stopwatch.id = :stopwatchId
    {$ofPlayer}
GROUP BY
  stopwatch.id, puzzle.id, manufacturer.id
SQL;

        /**
         * @var false|array{
         *     stopwatch_id: string,
         *     total_seconds: null|int,
         *     last_start_time: null|string,
         *     last_end_time: null|string,
         *     status: string,
         *     puzzle_id: null|string,
         *     puzzle_name: null|string,
         *     puzzle_image: null|string,
         *     puzzle_pieces_count: null|int,
         *     manufacturer_name: null|string,
         *     first_start_time: null|string,
         *     lap_count: int,
         *     stopwatch_name: null|string,
         *     prepared_at: null|string,
         *     kind: string,
         *     party_id: null|string,
         *     party_person_id: null|string,
         * } $row
         */
        $row = $this->database
            ->executeQuery($query, [
                'stopwatchId' => $stopwatchId,
                'each' => StopwatchKind::Each->value,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ] + ($ofPlayerId !== null ? ['ofPlayerId' => $ofPlayerId] : []))
            ->fetchAssociative();

        if (is_array($row) === false) {
            throw new StopwatchNotFound();
        }

        return StopwatchDetail::fromDatabaseRow($row, $this->clock->now());
    }

    /**
     * Their own, or one with one clock on several phones that they have joined: for what everybody in it may do (StopwatchUsers). Only for
     * somebody else's it asks a second time, so an own one costs what it always did
     *
     * @throws StopwatchNotFound
     */
    public function usedBy(string $stopwatchId, string $playerId): StopwatchDetail
    {
        try {
            return $this->byId($stopwatchId, $playerId);
        } catch (StopwatchNotFound $notTheirs) {
            if (Uuid::isValid($stopwatchId) === false || Uuid::isValid($playerId) === false) {
                throw $notTheirs;
            }

            $noBlock = StopwatchJoinRules::sqlNoBlock('stopwatch', ':playerId');
            $isInIt = $this->database->fetchOne(
                <<<SQL
SELECT 1
FROM stopwatch
INNER JOIN stopwatch_person person ON person.stopwatch_id = stopwatch.id AND person.player_id = :playerId AND person.joined_at IS NOT NULL AND person.gone_at IS NULL
WHERE stopwatch.id = :stopwatchId AND stopwatch.kind = :together AND {$noBlock}
SQL,
                ['stopwatchId' => $stopwatchId, 'playerId' => $playerId, 'together' => StopwatchKind::Together->value],
            );

            return $isInIt === false ? throw $notTheirs : $this->byId($stopwatchId);
        }
    }

    /**
     * @return array<StopwatchDetail>
     */
    public function allForPlayer(string $playerId): array
    {
        $now = $this->clock->now();

        return array_map(
            static fn (array $row): StopwatchDetail => StopwatchDetail::fromDatabaseRow($row, $now),
            $this->notFinished('stopwatch.player_id = :playerId', ['playerId' => $playerId]),
        );
    }

    /**
     * Those of other people with one clock on several phones that the player has joined: never one of their own stopwatches, they only open it.
     * Its owner is named, as on the page with "Join"; of the others only how many they are
     *
     * @return list<JoinedStopwatch>
     */
    public function joinedBy(string $playerId): array
    {
        $now = $this->clock->now();
        $noBlock = StopwatchJoinRules::sqlNoBlock('stopwatch', ':playerId');

        return array_map(
            static fn (array $row): JoinedStopwatch => new JoinedStopwatch(
                stopwatch: StopwatchDetail::fromDatabaseRow($row, $now),
                ownerName: PlayerDisplayName::of($row['owner_name'] ?? null, $row['owner_code'] ?? ''),
                othersCount: ($row['on_list'] ?? 1) - 1,
            ),
            $this->notFinished(
                <<<SQL
stopwatch.kind = :together
    AND stopwatch.id IN (SELECT person.stopwatch_id FROM stopwatch_person person WHERE person.player_id = :playerId AND person.joined_at IS NOT NULL AND person.gone_at IS NULL)
    AND {$noBlock}
SQL,
                ['playerId' => $playerId, 'together' => StopwatchKind::Together->value],
                <<<SQL
,
  (SELECT owner.name FROM player owner WHERE owner.id = stopwatch.player_id) AS owner_name,
  (SELECT owner.code FROM player owner WHERE owner.id = stopwatch.player_id) AS owner_code,
  (SELECT COUNT(*) FROM stopwatch_person person WHERE person.stopwatch_id = stopwatch.id AND person.gone_at IS NULL) AS on_list
SQL,
            ),
        );
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return list<array{
     *     stopwatch_id: string,
     *     total_seconds: null|int,
     *     last_start_time: null|string,
     *     last_end_time: null|string,
     *     status: string,
     *     puzzle_id: null|string,
     *     puzzle_name: null|string,
     *     puzzle_image: null|string,
     *     puzzle_pieces_count: null|int,
     *     manufacturer_name: null|string,
     *     first_start_time: null|string,
     *     lap_count: int,
     *     stopwatch_name: null|string,
     *     prepared_at: null|string,
     *     kind: string,
     *     owner_name?: null|string,
     *     owner_code?: string,
     *     on_list?: int,
     * }>
     */
    private function notFinished(string $whose, array $parameters, string $more = ''): array
    {
        $query = <<<SQL
SELECT
  stopwatch.id AS stopwatch_id, status,
  stopwatch.puzzle_id AS puzzle_id,
  puzzle.name AS puzzle_name,
  CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
  puzzle.pieces_count AS puzzle_pieces_count,
  manufacturer.name AS manufacturer_name,
  stopwatch.name AS stopwatch_name,
  stopwatch.kind,
  SUM(
    (EXTRACT(EPOCH FROM (lap->>'end')::timestamp - (lap->>'start')::timestamp))
  ) AS total_seconds,
  (laps->0->>'start')::timestamp AS first_start_time,
  jsonb_array_length(laps::jsonb) AS lap_count,
  (laps->(jsonb_array_length(laps::jsonb) - 1)->>'start')::timestamp AS last_start_time,
  (laps->(jsonb_array_length(laps::jsonb) - 1)->>'end')::timestamp AS last_end_time,
  -- A prepared one gets its id when it is made
  uuid_extract_timestamp(stopwatch.id) AT TIME ZONE 'UTC' AS prepared_at{$more}
FROM
  stopwatch
  LEFT JOIN puzzle ON puzzle.id = stopwatch.puzzle_id
  LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
  -- One that never ran has no lap, and is there all the same
  LEFT JOIN LATERAL JSONB_ARRAY_ELEMENTS(laps::jsonb) AS lap ON true
WHERE
    {$whose}
    AND stopwatch.status != :finishedStatus
GROUP BY
  stopwatch.id, puzzle.id, manufacturer.id
ORDER BY
  -- The one running first, then the puzzle worked on most recently; one that never ran by when it was prepared
  stopwatch.status = :runningStatus DESC,
  COALESCE(
    (stopwatch.laps->(jsonb_array_length(stopwatch.laps::jsonb) - 1)->>'end')::timestamp,
    (stopwatch.laps->(jsonb_array_length(stopwatch.laps::jsonb) - 1)->>'start')::timestamp,
    uuid_extract_timestamp(stopwatch.id) AT TIME ZONE 'UTC'
  ) DESC NULLS LAST
SQL;

        /**
         * @var list<array{
         *     stopwatch_id: string,
         *     total_seconds: null|int,
         *     last_start_time: null|string,
         *     last_end_time: null|string,
         *     status: string,
         *     puzzle_id: null|string,
         *     puzzle_name: null|string,
         *     puzzle_image: null|string,
         *     puzzle_pieces_count: null|int,
         *     manufacturer_name: null|string,
         *     first_start_time: null|string,
         *     lap_count: int,
         *     stopwatch_name: null|string,
         *     prepared_at: null|string,
         *     kind: string,
         *     owner_name?: null|string,
         *     owner_code?: string,
         *     on_list?: int,
         * }> $rows
         */
        $rows = $this->database
            ->executeQuery($query, [
                ...$parameters,
                'finishedStatus' => StopwatchStatus::Finished->value,
                'runningStatus' => StopwatchStatus::Running->value,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return $rows;
    }
}
