<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * The rounds a participant may solve in advance, and the counts the rules need (docs/features/online-competitions/
 * venue-parts.md §7). For the person's own link and the hosts only.
 */
readonly final class GetOnlineAdvanceRounds
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The online rounds of the participant's event where the choice of the hosts, a permission or a run of their entry
     * concerns them - AdvanceSolving decides for each
     *
     * @return list<string> round ids, by start
     */
    public function concerning(string $participantId): array
    {
        if (!Uuid::isValid($participantId)) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            <<<SQL
SELECT r.id
FROM competition_participant_round cpr
INNER JOIN competition_round r ON r.id = cpr.round_id
INNER JOIN online_round o ON o.round_id = r.id
WHERE cpr.participant_id = :participant
    AND (
        o.advance_access <> :off
        OR EXISTS (
            SELECT 1
            FROM online_advance_run run
            INNER JOIN online_entry oe ON oe.id = run.online_entry_id
            INNER JOIN competition_participant_round holder ON holder.id = oe.entry_id
            WHERE holder.id = cpr.id OR (cpr.team_id IS NOT NULL AND holder.team_id = cpr.team_id)
        )
    )
ORDER BY r.starts_at, r.id
SQL,
            ['participant' => strtolower($participantId), 'off' => OnlineAdvanceAccess::Off->value],
        );

        return $ids;
    }

    /**
     * How many entries of the round have started one (a dropped run takes no place), besides the given one
     */
    public function startedEntries(string $roundId, null|string $exceptOnlineEntryId = null): int
    {
        if (!Uuid::isValid($roundId)) {
            return 0;
        }

        $count = $this->database->fetchOne(
            <<<SQL
SELECT COUNT(DISTINCT run.online_entry_id)
FROM online_advance_run run
INNER JOIN online_entry oe ON oe.id = run.online_entry_id
INNER JOIN competition_participant_round cpr ON cpr.id = oe.entry_id
WHERE cpr.round_id = :round
    AND run.started_at_ms IS NOT NULL
    AND run.status <> :dropped
    AND run.online_entry_id <> :except
SQL,
            [
                'round' => strtolower($roundId),
                'dropped' => OnlineAdvanceRunStatus::Dropped->value,
                'except' => strtolower($exceptOnlineEntryId ?? Uuid::NIL),
            ],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Somebody of the entry was in the round while it ran (LiveOnlineEntry::tookPartCondition())
     */
    public function tookPartLive(string $onlineEntryId): bool
    {
        $tookPart = LiveOnlineEntry::tookPartCondition('oe', 'r');

        return Uuid::isValid($onlineEntryId) && $this->database->fetchOne(
            <<<SQL
SELECT 1
FROM online_entry oe
INNER JOIN competition_participant_round cpr ON cpr.id = oe.entry_id
INNER JOIN competition_round r ON r.id = cpr.round_id
WHERE oe.id = :onlineEntry AND {$tookPart}
SQL,
            ['onlineEntry' => strtolower($onlineEntryId)],
        ) !== false;
    }

    public function isTeamPermitted(string $roundId, string $teamId): bool
    {
        return $this->database->fetchOne(
            <<<SQL
SELECT 1
FROM online_advance_permission permission
INNER JOIN competition_participant_round cpr ON cpr.participant_id = permission.participant_id AND cpr.round_id = permission.round_id
WHERE permission.round_id = :round AND cpr.team_id = :team
LIMIT 1
SQL,
            ['round' => strtolower($roundId), 'team' => strtolower($teamId)],
        ) !== false;
    }

    /**
     * A run of the round was started - its end has something to release (OnlineRoundEndSafetyNet)
     */
    public function hasRuns(string $roundId): bool
    {
        return Uuid::isValid($roundId) && $this->database->fetchOne(
            <<<SQL
SELECT 1
FROM online_advance_run run
INNER JOIN online_entry oe ON oe.id = run.online_entry_id
INNER JOIN competition_participant_round cpr ON cpr.id = oe.entry_id
WHERE cpr.round_id = :round AND run.started_at_ms IS NOT NULL
LIMIT 1
SQL,
            ['round' => strtolower($roundId)],
        ) !== false;
    }

    /**
     * Accepted and not official yet: "2 results come in after the end" (the results desk, the stage's page - hosts only).
     * Without those that could not come in: they wait for a host, not for the end (AdvanceHosts::couldNotComeIn())
     */
    public function held(string $roundId): int
    {
        return count($this->heldEntries($roundId));
    }

    /**
     * Whose those are (RoundEntryRef) - hosts only
     *
     * @return list<string>
     */
    public function heldEntries(string $roundId): array
    {
        return $this->entriesWith($roundId, OnlineAdvanceRunStatus::Accepted, 'run.released_at IS NULL AND run.release_problem IS NULL');
    }

    /**
     * Whose recording was sent and waits for a host's decision - the entry's newest one, another may have been begun since
     *
     * @return list<string>
     */
    public function uncheckedEntries(string $roundId): array
    {
        return $this->entriesWith($roundId, OnlineAdvanceRunStatus::Sent, 'NOT EXISTS (SELECT 1 FROM online_advance_run newer WHERE newer.online_entry_id = run.online_entry_id AND newer.id > run.id)');
    }

    /**
     * @return list<string> RoundEntryRef
     */
    private function entriesWith(string $roundId, OnlineAdvanceRunStatus $status, string $condition): array
    {
        if (!Uuid::isValid($roundId)) {
            return [];
        }

        /** @var list<array{row_id: string, team_id: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cpr.id AS row_id, cpr.team_id
FROM online_advance_run run
INNER JOIN online_entry oe ON oe.id = run.online_entry_id
INNER JOIN competition_participant_round cpr ON cpr.id = oe.entry_id
WHERE cpr.round_id = :round AND run.status = :status AND {$condition}
ORDER BY run.id
SQL,
            ['round' => strtolower($roundId), 'status' => $status->value],
        );

        return array_map(
            static fn (array $row): string => ($row['team_id'] === null ? RoundEntryRef::participantRound($row['row_id']) : RoundEntryRef::team($row['team_id']))->toString(),
            $rows,
        );
    }
}
