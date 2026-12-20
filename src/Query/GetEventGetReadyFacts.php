<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Results\GetReadyFacts;
use SpeedPuzzling\Web\Results\GetReadyRoundFacts;
use SpeedPuzzling\Web\Results\GetReadyVenueFacts;
use SpeedPuzzling\Web\Value\DisplayKind;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\QrTagMode;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;

/**
 * The facts of the "Get ready" checklist on an event's edit page (W2 of the event creation wizard,
 * docs/features/competitions-management/toolkit/W-creation-wizard-research.md §3.10): **two statements** whatever the
 * number of rounds - the event with its counts, then its rounds with theirs. Organiser tooling: the caller checked
 * COMPETITION_EDIT. Entries are counted like GetRoundResultsOverview (solo: participants going; pairs/teams: teams).
 */
readonly final class GetEventGetReadyFacts
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     */
    public function of(string $competitionId, bool $toolkitAvailable): GetReadyFacts
    {
        if (Uuid::isValid($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $going = CompetitionParticipantGoing::sql('cp');
        $screen = DisplayKind::Screen->value;
        $overlay = DisplayKind::Overlay->value;
        $joinSource = ParticipantSource::JoinLink->value;
        $joinVia = ParticipantLinkMethod::JoinLink->value;
        // An edition is online by its series (EventIsOnline)
        $isOnline = EventIsOnline::sql('c', 'cs');

        $approved = IsCompetitionPubliclyVisible::SQL_APPROVED;
        $notDraft = IsCompetitionPubliclyVisible::SQL_NOT_DRAFT;

        $event = <<<SQL
SELECT
    c.is_draft,
    {$isOnline} AS is_online,
    c.date_from,
    c.date_to,
    c.registration_managed,
    c.capacity,
    c.qr_tag_mode,
    c.online_join_token,
    -- Kinds without "Competition" - with no round, a calendar event ("Something else", GetEventWizardState calendar_event)
    COALESCE(c.event_types <> '[]'::jsonb AND NOT c.event_types @> '["competition"]'::jsonb, false) AS calendar_kinds,
    (SELECT COUNT(*) FROM competition_participant cp WHERE cp.competition_id = c.id AND {$going}) AS participants_going,
    -- People on the list without a MySpeedPuzzling profile linked - the hub's "not linked" (GetParticipantLinkSummary)
    (SELECT COUNT(*) FROM competition_participant cp WHERE cp.competition_id = c.id AND cp.deleted_at IS NULL AND cp.player_id IS NULL) AS participants_not_linked,
    (SELECT COUNT(*) FROM competition_referee r WHERE r.competition_id = c.id) AS referees_count,
    (SELECT COUNT(*) FROM competition_display d WHERE d.competition_id = c.id AND d.kind = '{$screen}') AS screens_count,
    (SELECT COUNT(*) FROM competition_display d WHERE d.competition_id = c.id AND d.kind = '{$overlay}') AS overlays_count,
    -- Who came through the join link - CountOnlineJoiners' rule; counted only while the link is on
    CASE WHEN c.online_join_token IS NULL THEN 0 ELSE (
        SELECT COUNT(*) FROM competition_participant cp
        WHERE cp.competition_id = c.id AND cp.deleted_at IS NULL AND (cp.source = '{$joinSource}' OR cp.connected_via = '{$joinVia}')
    ) END AS online_joiners,
    v.slug AS venue_slug,
    v.passcode AS venue_passcode,
    v.is_open AS venue_is_open,
    v.organization_id AS venue_organization_id,
    {$approved} AS is_approved,
    {$notDraft} AS is_not_draft
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN online_venue v ON v.organization_id = COALESCE(c.organization_id, cs.organization_id)
WHERE c.id = :competitionId
SQL;

        /** @var false|array{is_draft: bool, is_online: bool, date_from: null|string, date_to: null|string, registration_managed: bool, capacity: null|int, participants_going: int|string, participants_not_linked: int|string, referees_count: int|string, screens_count: int|string, overlays_count: int|string, qr_tag_mode: null|string, calendar_kinds: bool, online_join_token: null|string, online_joiners: int|string, venue_slug: null|string, venue_passcode: null|string, venue_is_open: null|bool, venue_organization_id: null|string, is_approved: bool, is_not_draft: bool} $row */
        $row = $this->database->executeQuery($event, ['competitionId' => $competitionId])->fetchAssociative();

        if ($row === false) {
            throw new CompetitionNotFound();
        }

        $rounds = <<<SQL
SELECT
    cr.id,
    cr.name,
    cr.starts_at,
    cr.minutes_limit,
    cr.stopwatch_status,
    cr.stopwatch_started_at,
    cr.table_numbers_off,
    puzzles.puzzles_count,
    puzzles.secret_count,
    entries.total,
    entries.with_table_number,
    EXISTS (SELECT 1 FROM online_round o WHERE o.round_id = cr.id) AS uses_online_timing
FROM competition_round cr
LEFT JOIN LATERAL (
    SELECT
        COUNT(*) AS puzzles_count,
        COUNT(*) FILTER (WHERE crp.hide_until_round_starts) AS secret_count
    FROM competition_round_puzzle crp
    WHERE crp.round_id = cr.id
) puzzles ON true
LEFT JOIN LATERAL (
    SELECT
        COUNT(*) AS total,
        COUNT(entry.table_number) AS with_table_number
    FROM (
        SELECT cpr.table_number
        FROM competition_participant_round cpr
        INNER JOIN competition_participant cp ON cp.id = cpr.participant_id AND {$going}
        WHERE cpr.round_id = cr.id
            AND cr.category = 'solo'
        UNION ALL
        SELECT ct.table_number
        FROM competition_team ct
        WHERE ct.round_id = cr.id
            AND cr.category <> 'solo'
    ) entry
) entries ON true
WHERE cr.competition_id = :competitionId
ORDER BY cr.starts_at, cr.name, cr.id
SQL;

        $now = $this->clock->now();
        $date = static fn (null|string $value): null|DateTimeImmutable => $value !== null ? new DateTimeImmutable($value) : null;
        $roundFacts = [];

        foreach ($this->database->executeQuery($rounds, ['competitionId' => $competitionId])->fetchAllAssociative() as $round) {
            /** @var array{id: string, name: string, starts_at: string, minutes_limit: null|int, stopwatch_status: null|string, stopwatch_started_at: null|string, table_numbers_off: bool, puzzles_count: int|string, secret_count: int|string, total: int|string, with_table_number: int|string, uses_online_timing: bool} $round */
            $startedAt = $date($round['stopwatch_started_at']);

            $roundFacts[] = new GetReadyRoundFacts(
                roundId: $round['id'],
                name: $round['name'],
                startsAt: new DateTimeImmutable($round['starts_at']),
                minutesLimit: $round['minutes_limit'],
                stopwatchStatus: RoundStopwatchStatus::at($round['stopwatch_status'], $startedAt, $now),
                stopwatchStartedAt: $startedAt,
                tableNumbersOff: $round['table_numbers_off'],
                puzzlesCount: (int) $round['puzzles_count'],
                secretPuzzlesCount: (int) $round['secret_count'],
                entriesTotal: (int) $round['total'],
                entriesWithTableNumber: (int) $round['with_table_number'],
                usesOnlineTiming: $round['uses_online_timing'],
            );
        }

        return new GetReadyFacts(
            competitionId: strtolower($competitionId),
            isDraft: $row['is_draft'],
            isOnline: $row['is_online'],
            dateFrom: $date($row['date_from']),
            dateTo: $date($row['date_to']),
            registrationManaged: $row['registration_managed'],
            capacity: $row['capacity'],
            participantsGoing: (int) $row['participants_going'],
            participantsNotLinked: (int) $row['participants_not_linked'],
            refereesCount: (int) $row['referees_count'],
            screenDisplaysCount: (int) $row['screens_count'],
            overlayDisplaysCount: (int) $row['overlays_count'],
            qrTagMode: $row['qr_tag_mode'] !== null ? QrTagMode::tryFrom($row['qr_tag_mode']) : null,
            rounds: $roundFacts,
            toolkitAvailable: $toolkitAvailable,
            now: $now,
            calendarEvent: $row['calendar_kinds'] && $roundFacts === [],
            onlineJoinToken: $row['online_join_token'],
            onlineJoiners: (int) $row['online_joiners'],
            venue: $row['venue_slug'] !== null && $row['venue_passcode'] !== null && $row['venue_organization_id'] !== null
                ? new GetReadyVenueFacts($row['venue_organization_id'], $row['venue_slug'], $row['venue_passcode'], $row['venue_is_open'] === true, $row['is_approved'], $row['is_not_draft'] === false)
                : null,
        );
    }
}
