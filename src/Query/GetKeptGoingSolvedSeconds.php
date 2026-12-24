<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineExtraTime;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * How long each entry that kept going into the extra time and did not finish solved (docs/features/online-competitions/
 * extra-time.md, group 4) - the time its pieces' pace is worked out over on the round's results page, never the limit
 * (OnlineExtraTime::keptGoingSeconds(): to the "I have not finished" that stands, else to the extra time's end).
 *
 * Asked only for the entries with that mark. Two statements: the round's clock, then the stops of those entries' online
 * entries (a pair/team's hangs on its captain row, CompetitionTeam::onlineEntryRow()). An entry left out of the answer
 * has no known time and keeps its pace over the limit (PublishedRoundResults::unfinishedSeconds()): a round without its
 * clock any more (a Reset), or a mark a host set on an entry whose phone wrote nothing in this run - without a run we do
 * not know when it stopped.
 */
readonly final class GetKeptGoingSolvedSeconds
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<RoundEntryRef> $refs
     * @return array<string, int> seconds by entry ref (RoundEntryRef::toString())
     */
    public function forRound(string $roundId, array $refs): array
    {
        if ($refs === []) {
            return [];
        }

        /** @var false|array{stopwatch_status: null|string, stopwatch_started_at: null|string, stopwatch_stopped_at: null|string, minutes_limit: null|int|string, extra_minutes: null|int|string} $round */
        $round = $this->database->fetchAssociative(
            <<<SQL
SELECT cr.stopwatch_status, cr.stopwatch_started_at, cr.stopwatch_stopped_at, cr.minutes_limit, o.extra_minutes
FROM competition_round cr
INNER JOIN online_round o ON o.round_id = cr.id
WHERE cr.id = :roundId
SQL,
            ['roundId' => strtolower($roundId)],
        );

        if ($round === false || $round['minutes_limit'] === null || $round['extra_minutes'] === null || $round['stopwatch_started_at'] === null) {
            return [];
        }

        $clock = RoundClock::fromStopwatch(
            $round['stopwatch_status'],
            new DateTimeImmutable($round['stopwatch_started_at']),
            $round['stopwatch_stopped_at'] !== null ? new DateTimeImmutable($round['stopwatch_stopped_at']) : null,
            (int) $round['minutes_limit'],
            $this->clock->now(),
            (int) $round['extra_minutes'],
        );

        if ($clock->startedAtMs === null || $clock->extraEndsAtMs === null) {
            return [];
        }

        $rowIds = [];
        $teamIds = [];

        foreach ($refs as $ref) {
            if ($ref->isTeam()) {
                $teamIds[] = $ref->id;
            } else {
                $rowIds[] = $ref->id;
            }
        }

        // One row per stop event of an entry whose phone wrote in this run - one row without an event (all null) when it
        // never stopped; an entry with no row has no known run
        /** @var list<array{ref: string, id: null|string, type: null|string, client_ms: null|int|string, received_at_ms: null|int|string, payload: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT entry.ref, e.id, e.type, e.client_ms, e.received_at_ms, e.payload
FROM (
    SELECT 'participant_round:' || cpr.id::text AS ref, cpr.id AS row_id
    FROM competition_participant_round cpr
    WHERE cpr.id IN (:rowIds)
    UNION ALL
    SELECT 'team:' || ct.id::text AS ref, ct.online_captain_round_id AS row_id
    FROM competition_team ct
    WHERE ct.id IN (:teamIds)
        AND ct.online_captain_round_id IS NOT NULL
) entry
INNER JOIN online_entry oe ON oe.entry_id = entry.row_id
LEFT JOIN online_entry_event e ON e.online_entry_id = oe.id
    AND e.type IN (:types)
    AND e.client_ms >= :fromMs
WHERE EXISTS (
    SELECT 1
    FROM online_entry_event run_event
    WHERE run_event.online_entry_id = oe.id
        AND run_event.client_ms >= :fromMs
)
SQL,
            [
                'rowIds' => $rowIds,
                'teamIds' => $teamIds,
                'types' => [OnlineEventType::TimeUpStopped->value, OnlineEventType::TimeUpStoppedUndone->value],
                'fromMs' => $clock->startedAtMs,
            ],
            [
                'rowIds' => ArrayParameterType::STRING,
                'teamIds' => ArrayParameterType::STRING,
                'types' => ArrayParameterType::STRING,
                'fromMs' => ParameterType::INTEGER,
            ],
        );

        /** @var array<string, list<array{id: string, type: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>}>> $events */
        $events = [];

        foreach ($rows as $row) {
            $events[$row['ref']] ??= [];

            if ($row['id'] === null || $row['type'] === null) {
                continue;
            }

            $payload = is_string($row['payload']) ? json_decode($row['payload'], true) : null;

            /** @var array<string, mixed> $payload */
            $payload = is_array($payload) ? $payload : [];
            $events[$row['ref']][] = ['id' => (string) $row['id'], 'type' => $row['type'], 'client_ms' => (int) $row['client_ms'], 'received_at_ms' => (int) $row['received_at_ms'], 'payload' => $payload];
        }

        $seconds = [];

        foreach ($refs as $ref) {
            $key = $ref->toString();

            if (!array_key_exists($key, $events)) {
                continue;
            }

            $solved = OnlineExtraTime::keptGoingSeconds($clock, OnlineExtraTime::standingStop($events[$key], $clock->startedAtMs));

            if ($solved !== null) {
                $seconds[$key] = $solved;
            }
        }

        return $seconds;
    }
}
