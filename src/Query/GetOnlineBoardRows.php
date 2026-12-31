<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineFinishPictures;

/**
 * The raw facts of an online round's live board (docs/features/online-competitions/venue-parts.md §2 "Live results:
 * what counts") - OnlineBoard, the only caller, decides what they show. Two statements whatever the number of entrants:
 *
 * - round(): the round's clock columns, its online timing settings the board needs, whether its results are published, the
 *   piece count of its one puzzle (null for none or several);
 * - entries(): every entry of the round that is going (CompetitionParticipantGoing) - in a pair/team round one row per
 *   team (OnlineTeamEntrants), its online entry on the team's captain row -, with its official result, its online entry's
 *   review facts and the run's finish events (taps, undos, "Keep puzzling", the pieces at time-up) as
 *   OnlineEntryEventRepository::finishEventsOfRun() reads them, pictures around a tap included.
 *
 * **Ids only**: the participant ids of an entry (a team's going members), never a name, a country or a player - the
 * page names them through `people` (OnlinePeople), which hides a blocked player and masks a private one for its viewer.
 * The statements touch no `player` row.
 *
 * @phpstan-type OnlineBoardRoundRow array{
 *     roundId: string,
 *     competitionId: string,
 *     teams: bool,
 *     category: string,
 *     stopwatchStatus: null|string,
 *     startedAt: null|DateTimeImmutable,
 *     stoppedAt: null|DateTimeImmutable,
 *     minutesLimit: int,
 *     extraMinutes: null|int,
 *     resultsPublished: bool,
 *     confirmation: string,
 *     cameraMode: string,
 *     piecesTotal: null|int,
 * }
 * @phpstan-type OnlineBoardEvent array{id: string, type: string, device_id: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>, pictures: null|OnlineFinishPictures}
 * @phpstan-type OnlineBoardEntryRow array{
 *     entryId: string,
 *     participantIds: list<string>,
 *     resultSeconds: null|int,
 *     resultPiecesPlaced: null|int,
 *     resultDidNotStart: bool,
 *     resultInExtraTime: bool,
 *     resultSolvedOffline: bool,
 *     resultEnteredByPerson: bool,
 *     resultEnteredAt: null|DateTimeImmutable,
 *     onlineEntryId: null|string,
 *     ready: bool,
 *     contacted: bool,
 *     reviewStatus: null|string,
 *     confirmedMomentMs: null|int,
 *     autoConfirmed: bool,
 *     reportedMeasure: null|string,
 *     reportedPieces: null|int,
 *     events: list<OnlineBoardEvent>,
 * }
 */
readonly final class GetOnlineBoardRows
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return null|OnlineBoardRoundRow null: no such round, or no online timing in it
     */
    public function round(string $roundId): null|array
    {
        if (Uuid::isValid($roundId) === false) {
            return null;
        }

        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    cr.id,
    cr.competition_id,
    cr.category,
    cr.stopwatch_status,
    cr.stopwatch_started_at,
    cr.stopwatch_stopped_at,
    cr.minutes_limit,
    o.extra_minutes,
    cr.results_published_at IS NOT NULL AS results_published,
    o.confirmation,
    o.camera_mode,
    (
        SELECT CASE WHEN COUNT(*) = 1 AND MIN(p.pieces_count) > 0 THEN MAX(p.pieces_count) END
        FROM competition_round_puzzle crp
        INNER JOIN puzzle p ON p.id = crp.puzzle_id
        WHERE crp.round_id = cr.id
    ) AS pieces_total
FROM competition_round cr
INNER JOIN online_round o ON o.round_id = cr.id
WHERE cr.id = :roundId
SQL,
            ['roundId' => strtolower($roundId)],
        );

        if ($row === false) {
            return null;
        }

        return [
            'roundId' => self::string($row['id']) ?? '',
            'competitionId' => self::string($row['competition_id']) ?? '',
            'teams' => $row['category'] !== 'solo',
            'category' => self::string($row['category']) ?? 'solo',
            'stopwatchStatus' => self::string($row['stopwatch_status']),
            'startedAt' => self::moment($row['stopwatch_started_at']),
            'stoppedAt' => self::moment($row['stopwatch_stopped_at']),
            'minutesLimit' => self::integer($row['minutes_limit']) ?? 0,
            // The extra time after the limit (online-competitions/extra-time.md): a finish in it is a finish of the run
            'extraMinutes' => self::integer($row['extra_minutes']),
            'resultsPublished' => $row['results_published'] === true,
            'confirmation' => self::string($row['confirmation']) ?? '',
            'cameraMode' => self::string($row['camera_mode']) ?? '',
            'piecesTotal' => self::integer($row['pieces_total']),
        ];
    }

    /**
     * @param null|int $runStartedAtMs the start of the round's current run (RoundClock::$startedAtMs) - null: no run, no event
     * @return list<OnlineBoardEntryRow>
     */
    public function entries(string $roundId, bool $teams, null|int $runStartedAtMs): array
    {
        if (Uuid::isValid($roundId) === false) {
            return [];
        }

        $going = CompetitionParticipantGoing::sql('cp');
        $memberGoing = CompetitionParticipantGoing::sql('mp');
        // The board's order of a team's members: a hidden name must not tell its place in the alphabet (hidden-names.md)
        $memberOrder = GetPublicParticipantNames::sqlOrder('mp');

        if ($teams) {
            $entrants = <<<SQL
SELECT
    e.entry_id,
    e.result_seconds,
    e.result_pieces_placed,
    e.result_did_not_start,
    e.result_in_extra_time,
    e.result_solved_offline_at,
    e.result_entered_by_id,
    e.result_entered_at,
    oe.id AS online_entry_id,
    oe.ready_at,
    oe.review_status,
    oe.confirmed_moment_ms,
    oe.auto_confirmed_at,
    oe.reported_measure,
    oe.reported_pieces,
    (
        SELECT json_agg(m.participant_id ORDER BY {$memberOrder}, mp.id)
        FROM competition_participant_round m
        INNER JOIN competition_participant mp ON mp.id = m.participant_id
        WHERE m.team_id = e.team_id
            AND {$memberGoing}
    ) AS participant_ids
FROM (
SQL . OnlineTeamEntrants::sql() . <<<SQL
) e
LEFT JOIN online_entry oe ON oe.entry_id = e.online_row_id
SQL;
            $order = 'ORDER BY entrant.entry_id';
        } else {
            $entrants = <<<SQL
SELECT
    cpr.id AS entry_id,
    cpr.result_seconds,
    cpr.result_pieces_placed,
    cpr.result_did_not_start,
    cpr.result_in_extra_time,
    cpr.result_solved_offline_at,
    cpr.result_entered_by_id,
    cpr.result_entered_at,
    oe.id AS online_entry_id,
    oe.ready_at,
    oe.review_status,
    oe.confirmed_moment_ms,
    oe.auto_confirmed_at,
    oe.reported_measure,
    oe.reported_pieces,
    json_build_array(cp.id) AS participant_ids
FROM competition_participant_round cpr
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
LEFT JOIN online_entry oe ON oe.entry_id = cpr.id
WHERE cpr.round_id = :roundId
    AND {$going}
SQL;
            $order = 'ORDER BY entrant.entry_id';
        }

        $pictures = OnlineFinishPictureFacts::columns('e');
        $ofTheRun = $runStartedAtMs === null ? 'AND FALSE' : 'AND e.client_ms >= :runStartedAtMs';

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    entrant.*,
    (
        SELECT json_agg(json_build_object(
            'id', ev.id,
            'type', ev.type,
            'device_id', ev.device_id,
            'client_ms', ev.client_ms,
            'received_at_ms', ev.received_at_ms,
            'payload', ev.payload,
            'own_picture', ev.own_picture,
            'last_periodic_ms', ev.last_periodic_ms
        ) ORDER BY ev.client_ms, ev.id)
        FROM (
            SELECT e.id::text AS id, e.type, e.device_id, e.client_ms, e.received_at_ms, e.payload,
            {$pictures}
            FROM online_entry_event e
            WHERE e.online_entry_id = entrant.online_entry_id
                AND e.type IN (:tap, :undone, :continued, :pieces, :stopped, :stoppedUndone)
                {$ofTheRun}
        ) ev
    ) AS events,
    -- The live page wrote something (consent, ready, ...). Not the online entry alone: a run solved in advance
    -- has one too, and nobody but the hosts may notice it before the round's end (AdvanceRunSecrecyTest)
    EXISTS (SELECT 1 FROM online_entry_event c WHERE c.online_entry_id = entrant.online_entry_id) AS contacted
FROM ({$entrants}) entrant
{$order}
SQL,
            [
                'roundId' => strtolower($roundId),
                'tap' => OnlineEventType::FinishButton->value,
                'undone' => OnlineEventType::FinishButtonUndone->value,
                'continued' => OnlineEventType::FinishButtonContinued->value,
                'pieces' => OnlineEventType::TimeUpPieces->value,
                // "I have not finished" and its undo: a stop told late waits for a host (OnlineLateReport::ofStop())
                'stopped' => OnlineEventType::TimeUpStopped->value,
                'stoppedUndone' => OnlineEventType::TimeUpStoppedUndone->value,
                ...($runStartedAtMs === null ? [] : ['runStartedAtMs' => $runStartedAtMs]),
            ],
            $runStartedAtMs === null ? [] : ['runStartedAtMs' => ParameterType::INTEGER],
        );

        return array_map(self::entry(...), $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return OnlineBoardEntryRow
     */
    private static function entry(array $row): array
    {
        $ids = is_string($row['participant_ids']) ? json_decode($row['participant_ids'], true) : null;

        return [
            'entryId' => strtolower(self::string($row['entry_id']) ?? ''),
            'participantIds' => array_values(array_map(strtolower(...), array_filter(is_array($ids) ? $ids : [], is_string(...)))),
            'resultSeconds' => self::integer($row['result_seconds']),
            'resultPiecesPlaced' => self::integer($row['result_pieces_placed']),
            'resultDidNotStart' => $row['result_did_not_start'] === true,
            // The official result's extra time mark (docs/features/online-competitions/extra-time.md)
            'resultInExtraTime' => $row['result_in_extra_time'] === true,
            // Official only: a recorded solve says nothing before its release (AdvanceRunSecrecyTest)
            'resultSolvedOffline' => $row['result_solved_offline_at'] !== null,
            'resultEnteredByPerson' => $row['result_entered_by_id'] !== null,
            'resultEnteredAt' => self::moment($row['result_entered_at']),
            'onlineEntryId' => self::string($row['online_entry_id']),
            'ready' => $row['ready_at'] !== null,
            'contacted' => $row['contacted'] === true,
            'reviewStatus' => self::string($row['review_status']),
            'confirmedMomentMs' => self::integer($row['confirmed_moment_ms']),
            'autoConfirmed' => $row['auto_confirmed_at'] !== null,
            'reportedMeasure' => self::string($row['reported_measure']),
            'reportedPieces' => self::integer($row['reported_pieces']),
            'events' => self::events($row['events']),
        ];
    }

    /**
     * @return list<OnlineBoardEvent>
     */
    private static function events(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;
        $events = [];

        foreach (is_array($decoded) ? $decoded : [] as $event) {
            if (!is_array($event) || array_is_list($event)) {
                continue;
            }

            /** @var array<string, mixed> $event */
            $payload = $event['payload'] ?? null;
            /** @var array<string, mixed> $payload */
            $payload = is_array($payload) && ($payload === [] || !array_is_list($payload)) ? $payload : [];

            $events[] = [
                'id' => self::string($event['id'] ?? null) ?? '',
                'type' => self::string($event['type'] ?? null) ?? '',
                'device_id' => self::string($event['device_id'] ?? null) ?? '',
                'client_ms' => self::integer($event['client_ms'] ?? null) ?? 0,
                'received_at_ms' => self::integer($event['received_at_ms'] ?? null) ?? 0,
                'payload' => $payload,
                'pictures' => OnlineFinishPictureFacts::of($event),
            ];
        }

        return $events;
    }

    private static function moment(mixed $value): null|DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    private static function string(mixed $value): null|string
    {
        return is_string($value) ? $value : null;
    }

    private static function integer(mixed $value): null|int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
