<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineFinishPictures;
use SpeedPuzzling\Web\Value\OnlineMediaKind;

/**
 * The control room's grid of an online round (docs/features/online-competitions/implementation-plan.md WP 1.7): every
 * participant entered in the round and going (CompetitionParticipantGoing), with their online entry's summary - ready,
 * the device holding it, the clock quality at ready, what they reported at time-up, the review status and flags -, the
 * last Finished tap of the round's current run that was not taken back (a `finish.button.undone` or
 * `finish.button.continued` - "Keep puzzling" - names the tap it takes back: `{eventId}`; a run is one start of the round clock - an earlier run's taps lie before its start), the latest finish
 * candidate of the run (Phase 2: raised hands the phone's detector held - with how many the run has), when the pieces
 * reported at time-up were meant and received, whether there is an official result, and the latest
 * uploaded periodic photo; which of its devices were paired with a code (OnlineDevicePairs) and the pictures around the tap
 * (OnlineFinishPictures). One statement, whatever the number of participants; the photos' rows in one more
 * (latestPhotos()) - pinned by OnlineLiveQueryBudgetTest. A pair/team round has one row per team (OnlineTeamEntrants,
 * docs/features/online-competitions/join-link.md §3.3) - labelled by the team, its online entry the captain's.
 *
 * `ahead`: the entry solved the round in advance (venue-parts.md §7) - the status of that run; nobody to wait for, and no
 * alarm. The control room is a page of the hosts, who may know it.
 *
 * @phpstan-type OnlineLiveRow array{
 *     participant_id: string,
 *     name: string,
 *     country: null|string,
 *     entry_id: string,
 *     presence_key: string,
 *     online_entry_id: null|string,
 *     active_device_id: null|string,
 *     ready_at_ms: null|int,
 *     clock_rtt_ms: null|float,
 *     reported_measure: null|string,
 *     reported_pieces: null|int,
 *     review_status: null|string,
 *     flags: list<string>,
 *     pieces_ms: null|int,
 *     pieces_received_ms: null|int,
 *     has_result: bool,
 *     result_entered_by_person: bool,
 *     result_entered_at: null|\DateTimeImmutable,
 *     tap_id: null|string,
 *     tap_ms: null|int,
 *     tap_received_ms: null|int,
 *     candidate_id: null|string,
 *     candidate_ms: null|int,
 *     candidate_received_ms: null|int,
 *     candidate_count: int,
 *     photo_id: null|string,
 *     photo_taken_ms: null|int,
 *     pairs: list<array{string, string}>,
 *     pictures: null|OnlineFinishPictures,
 *     ahead: null|string,
 *     stop_id?: null|string,
 *     stop_ms?: null|int,
 *     stop_received_ms?: null|int,
 * }
 */
readonly final class GetOnlineLiveParticipants
{
    public function __construct(
        private Connection $database,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param null|int $runStartedAtMs the start of the round's current run (RoundClock::$startedAtMs) - null: no run, no tap
     * @param bool $teams a pair/team round - one row per team (OnlineTeamEntrants)
     * @param bool $extraTime a round with extra time (docs/features/online-competitions/extra-time.md): with the
     *                        "I have not finished" that stands (`stop_*` - OnlineExtraTime::standingStop()'s rule: the
     *                        run's latest `timeup.stopped` no `timeup.stopped.undone` takes back), in the same statement
     * @return list<OnlineLiveRow>
     */
    public function forRound(string $roundId, null|int $runStartedAtMs, bool $teams = false, bool $extraTime = false): array
    {
        if (Uuid::isValid($roundId) === false) {
            return [];
        }

        $going = CompetitionParticipantGoing::sql('cp');
        // Never an entry that exists only for a solve recorded in advance (venue-parts.md §7)
        $live = LiveOnlineEntry::condition('oe');

        // A pair/team round: one row per team (join-link.md §3.3, OnlineTeamEntrants), its online entry on the captain's row
        if ($teams) {
            $entrant = 'e.participant_id, e.name, e.country, e.entry_id, e.presence_key';
            $entrants = "FROM (" . OnlineTeamEntrants::sql() . ") e\nLEFT JOIN online_entry oe ON oe.entry_id = e.online_row_id AND {$live}";
            $where = 'ORDER BY lower(e.name), e.participant_id';
        } else {
            $entrant = 'cp.id AS participant_id, cp.name, cp.country, cpr.id AS entry_id, cp.id AS presence_key';
            $entrants = "FROM competition_participant_round cpr\nINNER JOIN competition_participant cp ON cp.id = cpr.participant_id\nLEFT JOIN online_entry oe ON oe.entry_id = cpr.id AND {$live}";
            $where = "WHERE cpr.round_id = :roundId\n    AND {$going}\nORDER BY lower(cp.name), cp.id";
        }

        // The devices paired with a code (venue.md §4) - on any member's link of a team
        $pairedOn = $teams
            ? 'code.participant_id IN (SELECT member.participant_id FROM competition_participant_round member WHERE member.team_id = e.team_id)'
            : 'code.participant_id = cp.id';
        $pictures = OnlineFinishPictureFacts::columns('e');
        $aheadOf = $teams
            ? 'IN (SELECT member.id FROM competition_participant_round member WHERE member.team_id = e.team_id)'
            : '= cpr.id';
        $resultOf = $teams ? 'e' : 'cpr';
        $hasResult = "({$resultOf}.result_seconds IS NOT NULL OR {$resultOf}.result_pieces_placed IS NOT NULL OR {$resultOf}.result_did_not_start)";
        $tapOfTheRun = $runStartedAtMs === null ? 'AND FALSE' : 'AND e.client_ms >= :runStartedAtMs';
        $stopColumns = $extraTime ? "\n    stop.id AS stop_id,\n    stop.client_ms AS stop_ms,\n    stop.received_at_ms AS stop_received_ms," : '';
        $stopJoin = $extraTime ? <<<SQL
LEFT JOIN LATERAL (
    SELECT e.id, e.client_ms, e.received_at_ms
    FROM online_entry_event e
    WHERE e.online_entry_id = oe.id
        AND e.type = :stopped
        {$tapOfTheRun}
        AND NOT EXISTS (
            SELECT 1
            FROM online_entry_event undone
            WHERE undone.online_entry_id = e.online_entry_id
                AND undone.type = :stoppedUndone
                AND lower(undone.payload->>'eventId') = e.id::text
        )
    ORDER BY e.client_ms DESC, e.received_at_ms DESC
    LIMIT 1
) stop ON TRUE
SQL : '';

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    {$entrant},
    oe.id AS online_entry_id,
    oe.active_device_id,
    (EXTRACT(EPOCH FROM oe.ready_at) * 1000)::bigint AS ready_at_ms,
    oe.clock_rtt_ms,
    oe.reported_measure,
    oe.reported_pieces,
    oe.review_status,
    oe.flags,
    {$hasResult} AS has_result,
    {$resultOf}.result_entered_by_id,
    {$resultOf}.result_entered_at,
    pieces.client_ms AS pieces_ms,
    pieces.received_at_ms AS pieces_received_ms,
    tap.id AS tap_id,
    tap.client_ms AS tap_ms,
    tap.received_at_ms AS tap_received_ms,
    tap.own_picture,
    tap.last_periodic_ms,
    candidate.id AS candidate_id,
    candidate.client_ms AS candidate_ms,
    candidate.received_at_ms AS candidate_received_ms,
    candidate.candidates AS candidate_count,
    photo.id AS photo_id,
    photo.taken_ms AS photo_taken_ms,{$stopColumns}
    (
        SELECT json_agg(json_build_array(code.device_id, code.used_by_device_id))
        FROM online_pairing_code code
        WHERE {$pairedOn}
            AND code.used_by_device_id IS NOT NULL
    ) AS pairs,
    (
        SELECT run.status
        FROM online_advance_run run
        INNER JOIN online_entry solved ON solved.id = run.online_entry_id
        WHERE solved.entry_id {$aheadOf}
            AND run.started_at_ms IS NOT NULL
            AND run.status <> :dropped
        ORDER BY run.started_at_ms DESC
        LIMIT 1
    ) AS ahead
{$entrants}
LEFT JOIN LATERAL (
    SELECT e.id, e.client_ms, e.received_at_ms,
    {$pictures}
    FROM online_entry_event e
    WHERE e.online_entry_id = oe.id
        AND e.type = :tap
        {$tapOfTheRun}
        AND NOT EXISTS (
            SELECT 1
            FROM online_entry_event undone
            WHERE undone.online_entry_id = e.online_entry_id
                AND undone.type IN (:undone, :continued)
                AND lower(undone.payload->>'eventId') = e.id::text
        )
    ORDER BY e.client_ms DESC
    LIMIT 1
) tap ON TRUE
LEFT JOIN LATERAL (
    SELECT e.client_ms, e.received_at_ms
    FROM online_entry_event e
    WHERE e.online_entry_id = oe.id
        AND e.type = :pieces
        {$tapOfTheRun}
    ORDER BY e.client_ms DESC, e.received_at_ms DESC
    LIMIT 1
) pieces ON TRUE
LEFT JOIN LATERAL (
    SELECT e.id, e.client_ms, e.received_at_ms, COUNT(*) OVER () AS candidates
    FROM online_entry_event e
    WHERE e.online_entry_id = oe.id
        AND e.type = :candidate
        {$tapOfTheRun}
    ORDER BY e.client_ms DESC
    LIMIT 1
) candidate ON TRUE
LEFT JOIN LATERAL (
    SELECT m.id, m.taken_ms
    FROM online_entry_media m
    WHERE m.online_entry_id = oe.id
        AND m.kind = :periodic
        AND m.advance_run_id IS NULL
        AND m.uploaded_at_ms IS NOT NULL
    ORDER BY m.taken_ms DESC
    LIMIT 1
) photo ON TRUE
{$stopJoin}
{$where}
SQL,
            [
                'roundId' => strtolower($roundId),
                'tap' => OnlineEventType::FinishButton->value,
                'undone' => OnlineEventType::FinishButtonUndone->value,
                'continued' => OnlineEventType::FinishButtonContinued->value,
                'candidate' => OnlineEventType::FinishCandidate->value,
                'pieces' => OnlineEventType::TimeUpPieces->value,
                'periodic' => OnlineMediaKind::Periodic->value,
                'dropped' => OnlineAdvanceRunStatus::Dropped->value,
                ...($extraTime ? ['stopped' => OnlineEventType::TimeUpStopped->value, 'stoppedUndone' => OnlineEventType::TimeUpStoppedUndone->value] : []),
                ...($runStartedAtMs === null ? [] : ['runStartedAtMs' => $runStartedAtMs]),
            ],
            $runStartedAtMs === null ? [] : ['runStartedAtMs' => ParameterType::INTEGER],
        );

        return array_map(self::row(...), $rows);
    }

    /**
     * The latest photos' rows, for their short-lived URLs (OnlineMediaStorage::presignGet() takes the media) - one
     * statement for all of them.
     *
     * @param list<string> $mediaIds
     * @return array<string, OnlineEntryMedia> media id => media
     */
    public function latestPhotos(array $mediaIds): array
    {
        $mediaIds = array_values(array_filter($mediaIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($mediaIds === []) {
            return [];
        }

        /** @var list<OnlineEntryMedia> $media */
        $media = $this->entityManager->createQueryBuilder()
            ->select('media')
            ->from(OnlineEntryMedia::class, 'media')
            ->where('media.id IN (:ids)')
            ->setParameter('ids', $mediaIds)
            ->getQuery()
            ->getResult();

        $byId = [];

        foreach ($media as $item) {
            $byId[$item->id->toString()] = $item;
        }

        return $byId;
    }

    /**
     * @param array<string, mixed> $row
     * @return OnlineLiveRow
     */
    private static function row(array $row): array
    {
        return [
            'participant_id' => self::string($row['participant_id']) ?? '',
            'name' => self::string($row['name']) ?? '',
            'country' => self::string($row['country']),
            'entry_id' => self::string($row['entry_id']) ?? '',
            'presence_key' => self::string($row['presence_key']) ?? '',
            'online_entry_id' => self::string($row['online_entry_id']),
            'active_device_id' => self::string($row['active_device_id']),
            'ready_at_ms' => self::integer($row['ready_at_ms']),
            'clock_rtt_ms' => is_numeric($row['clock_rtt_ms']) ? (float) $row['clock_rtt_ms'] : null,
            'reported_measure' => self::string($row['reported_measure']),
            'reported_pieces' => self::integer($row['reported_pieces']),
            'review_status' => self::string($row['review_status']),
            'flags' => self::flags($row['flags']),
            'has_result' => $row['has_result'] === true,
            'result_entered_by_person' => $row['result_entered_by_id'] !== null,
            'result_entered_at' => self::moment($row['result_entered_at']),
            'pieces_ms' => self::integer($row['pieces_ms']),
            'pieces_received_ms' => self::integer($row['pieces_received_ms']),
            'tap_id' => self::string($row['tap_id']),
            'tap_ms' => self::integer($row['tap_ms']),
            'tap_received_ms' => self::integer($row['tap_received_ms']),
            'candidate_id' => self::string($row['candidate_id']),
            'candidate_ms' => self::integer($row['candidate_ms']),
            'candidate_received_ms' => self::integer($row['candidate_received_ms']),
            'candidate_count' => self::integer($row['candidate_count']) ?? 0,
            'photo_id' => self::string($row['photo_id']),
            'photo_taken_ms' => self::integer($row['photo_taken_ms']),
            'pairs' => self::pairs($row['pairs']),
            'pictures' => OnlineFinishPictureFacts::of($row),
            'ahead' => self::string($row['ahead']),
            ...(array_key_exists('stop_ms', $row) ? [
                'stop_id' => self::string($row['stop_id']),
                'stop_ms' => self::integer($row['stop_ms']),
                'stop_received_ms' => self::integer($row['stop_received_ms']),
            ] : []),
        ];
    }

    /**
     * @return list<array{string, string}>
     */
    private static function pairs(mixed $value): array
    {
        $pairs = [];
        $decoded = is_string($value) ? json_decode($value, true) : null;

        foreach (is_array($decoded) ? $decoded : [] as $pair) {
            if (is_array($pair) && is_string($pair[0] ?? null) && is_string($pair[1] ?? null)) {
                $pairs[] = [$pair[0], $pair[1]];
            }
        }

        return $pairs;
    }

    private static function string(mixed $value): null|string
    {
        return is_string($value) ? $value : null;
    }

    private static function integer(mixed $value): null|int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * A timestamp column - stored in UTC
     */
    public static function moment(mixed $value): null|\DateTimeImmutable
    {
        return is_string($value) ? new \DateTimeImmutable($value, new \DateTimeZone('UTC')) : null;
    }

    /**
     * @return list<string>
     */
    public static function flags(mixed $value): array
    {
        $flags = is_string($value) ? json_decode($value, true) : null;

        if (!is_array($flags)) {
            return [];
        }

        return array_values(array_filter($flags, is_string(...)));
    }
}
