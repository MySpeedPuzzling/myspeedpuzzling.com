<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ModerationEscalationListItem;
use SpeedPuzzling\Web\Results\ModerationEscalationOverview;
use SpeedPuzzling\Web\Value\EscalationSubject;

/**
 * "Not sure" of the moderators (docs/features/moderation-escalation.md), as the review pages and the "Passed to the
 * team" page read it. An escalation is with the team while it is not handed back **and the item still waits** - the
 * item's own state is read here (a change/merge request pending, a new puzzle unapproved, a time case pending), so a
 * decision, an outdated request or a merged puzzle ends it without anything written. Times of the time verification
 * queue are read only for their puzzle (the suspicious_time_case's time) - nothing is counted.
 */
readonly final class GetModerationEscalations
{
    private const string OVERVIEW_COLUMNS = <<<SQL
    e.id AS escalation_id,
    e.subject,
    e.subject_id,
    e.escalated_by_id,
    escalated_by.name AS escalated_by_name,
    escalated_by.code AS escalated_by_code,
    e.escalated_at,
    e.note,
    e.returned_at,
    returned_by.name AS returned_by_name,
    e.return_note
SQL;

    private const string ITEM_FROM = <<<SQL
FROM moderation_escalation e
LEFT JOIN player escalated_by ON escalated_by.id = e.escalated_by_id
LEFT JOIN player returned_by ON returned_by.id = e.returned_by_id
LEFT JOIN puzzle_change_request pcr ON e.subject = 'change_request' AND pcr.id = e.subject_id
LEFT JOIN puzzle pcr_puzzle ON pcr_puzzle.id = pcr.puzzle_id
LEFT JOIN player pcr_reviewer ON pcr_reviewer.id = pcr.reviewed_by_id
LEFT JOIN puzzle_merge_request pmr ON e.subject = 'merge_request' AND pmr.id = e.subject_id
LEFT JOIN puzzle pmr_puzzle ON pmr_puzzle.id = pmr.source_puzzle_id
LEFT JOIN player pmr_reviewer ON pmr_reviewer.id = pmr.reviewed_by_id
LEFT JOIN puzzle approval ON e.subject = 'puzzle_approval' AND approval.id = e.subject_id
LEFT JOIN player approval_reviewer ON approval_reviewer.id = approval.approved_by_id
LEFT JOIN puzzle_box_suggestion box_card ON e.subject = 'puzzle_box' AND box_card.id = e.subject_id
LEFT JOIN LATERAL (
    SELECT box_member.id, box_member.name, box_member.image FROM puzzle box_member
    WHERE box_member.id = (box_card.puzzle_ids ->> 0)::uuid
) box_puzzle ON true
LEFT JOIN player box_reviewer ON box_reviewer.id = box_card.decided_by_id
LEFT JOIN suspicious_time_case stc ON e.subject = 'time_case' AND stc.id = e.subject_id
LEFT JOIN puzzle_solving_time stc_time ON stc_time.id = stc.time_id
LEFT JOIN puzzle stc_puzzle ON stc_puzzle.id = stc_time.puzzle_id
LEFT JOIN player stc_decider ON stc_decider.id = stc.decided_by_id
SQL;

    // The item's own state - 'pending' while it waits for a decision (a new puzzle merged away or deleted = 'gone')
    private const string ITEM_STATUS = <<<SQL
CASE e.subject
    WHEN 'change_request' THEN COALESCE(pcr.status, 'gone')
    WHEN 'merge_request' THEN COALESCE(pmr.status, 'gone')
    WHEN 'puzzle_approval' THEN CASE WHEN approval.id IS NULL THEN 'gone' WHEN approval.approved THEN 'approved' ELSE 'pending' END
    WHEN 'puzzle_box' THEN COALESCE(box_card.status, 'gone')
    WHEN 'time_case' THEN CASE WHEN stc.id IS NULL THEN 'gone' WHEN stc.detected_at > e.escalated_at THEN 'raised_again' ELSE stc.status END
END
SQL;

    // A time case the scan raised again after it had ended (SuspiciousTimeCase::reopen()) is new work - its earlier
    // escalation does not lock it
    private const string NOT_LEFT_BEHIND = <<<SQL
(e.subject <> 'time_case' OR EXISTS (SELECT 1 FROM suspicious_time_case reraised WHERE reraised.id = e.subject_id AND reraised.detected_at <= e.escalated_at))
SQL;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The latest escalation of each item (open or handed back) - for the review queues and pages. One statement.
     *
     * @param list<string> $subjectIds
     * @return array<string, ModerationEscalationOverview> by subject id
     */
    public function latestFor(EscalationSubject $subject, array $subjectIds): array
    {
        $subjectIds = array_values(array_unique(array_map('strtolower', array_filter($subjectIds, static fn (string $id): bool => Uuid::isValid($id)))));

        if ($subjectIds === []) {
            return [];
        }

        $columns = self::OVERVIEW_COLUMNS;
        $notLeftBehind = self::NOT_LEFT_BEHIND;

        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT DISTINCT ON (e.subject_id) {$columns}
FROM moderation_escalation e
LEFT JOIN player escalated_by ON escalated_by.id = e.escalated_by_id
LEFT JOIN player returned_by ON returned_by.id = e.returned_by_id
WHERE e.subject = :subject AND e.subject_id IN (:subjectIds) AND {$notLeftBehind}
ORDER BY e.subject_id, e.escalated_at DESC, e.id DESC
SQL, [
            'subject' => $subject->value,
            'subjectIds' => $subjectIds,
        ], [
            'subjectIds' => ArrayParameterType::STRING,
        ]);

        $escalations = [];

        foreach ($rows as $row) {
            /** @var array{escalation_id: string, subject: string, subject_id: string, escalated_by_id: null|string, escalated_by_name: null|string, escalated_by_code: null|string, escalated_at: string, note: null|string, returned_at: null|string, returned_by_name: null|string, return_note: null|string} $row */
            $escalations[$row['subject_id']] = ModerationEscalationOverview::fromDatabaseRow($row);
        }

        return $escalations;
    }

    public function latestOf(EscalationSubject $subject, string $subjectId): null|ModerationEscalationOverview
    {
        return $this->latestFor($subject, [$subjectId])[strtolower($subjectId)] ?? null;
    }

    /**
     * What waits for the team, as one scalar SQL expression - the admins' key-menu badge counts it inside
     * GetAdminQueueCounts' one statement (pages pin their statement counts).
     */
    public static function sqlCountWaitingForTeam(): string
    {
        $from = self::ITEM_FROM;
        $status = self::ITEM_STATUS;

        return <<<SQL
(SELECT COUNT(*)
{$from}
WHERE e.returned_at IS NULL AND ({$status}) = 'pending')
SQL;
    }

    public function countWaitingForTeam(): int
    {
        $count = $this->database->fetchOne('SELECT ' . self::sqlCountWaitingForTeam());

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Waiting for the team, the oldest first.
     *
     * @return list<ModerationEscalationListItem>
     */
    public function waitingForTeam(): array
    {
        return $this->items("e.returned_at IS NULL AND (" . self::ITEM_STATUS . ") = 'pending'", 'e.escalated_at ASC, e.id', 500);
    }

    /**
     * Decided by the team or handed back - the newest first.
     *
     * @return list<ModerationEscalationListItem>
     */
    public function answered(int $limit = 100): array
    {
        return $this->items("NOT (e.returned_at IS NULL AND (" . self::ITEM_STATUS . ") = 'pending')", 'e.escalated_at DESC, e.id DESC', $limit);
    }

    /**
     * @return list<ModerationEscalationListItem>
     */
    private function items(string $where, string $orderBy, int $limit): array
    {
        $columns = self::OVERVIEW_COLUMNS;
        $from = self::ITEM_FROM;
        $status = self::ITEM_STATUS;

        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    {$columns},
    COALESCE(pcr_puzzle.id, pmr_puzzle.id, approval.id, box_puzzle.id, stc_puzzle.id) AS puzzle_id,
    COALESCE(pcr_puzzle.name, pmr_puzzle.name, pmr.source_puzzle_name, approval.name, box_puzzle.name, stc_puzzle.name) AS puzzle_name,
    COALESCE(pcr_puzzle.image, pmr_puzzle.image, approval.image, box_puzzle.image, stc_puzzle.image) AS puzzle_image,
    {$status} AS item_status,
    COALESCE(pcr_reviewer.name, pmr_reviewer.name, approval_reviewer.name, box_reviewer.name, stc_decider.name) AS decided_by_name,
    CASE e.subject
        WHEN 'change_request' THEN pcr.rejection_reason
        WHEN 'merge_request' THEN pmr.rejection_reason
        WHEN 'time_case' THEN stc.moderator_note
    END AS decision_note
{$from}
WHERE {$where}
ORDER BY {$orderBy}
LIMIT :limit
SQL, ['limit' => $limit]);

        return array_map(static function (array $row): ModerationEscalationListItem {
            /** @var array{escalation_id: string, subject: string, subject_id: string, escalated_by_id: null|string, escalated_by_name: null|string, escalated_by_code: null|string, escalated_at: string, note: null|string, returned_at: null|string, returned_by_name: null|string, return_note: null|string, puzzle_id: null|string, puzzle_name: null|string, puzzle_image: null|string, item_status: string, decided_by_name: null|string, decision_note: null|string} $row */
            return new ModerationEscalationListItem(
                escalation: ModerationEscalationOverview::fromDatabaseRow($row),
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                puzzleImage: $row['puzzle_image'],
                itemStatus: $row['item_status'],
                decidedByName: $row['decided_by_name'],
                decisionNote: $row['decision_note'],
            );
        }, $rows);
    }
}
