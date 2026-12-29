<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\ModerationItemDecision;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;

/**
 * Where one review item stands right now - one small statement, read when a reviewer's decision was refused because
 * somebody decided first, and on every presence heartbeat (docs/features/moderation-presence.md). Null = the viewer
 * cannot open the item (unknown, or kept secret by a competition - moderators never see those).
 */
readonly final class GetModerationItemDecision
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function of(EscalationSubject $subject, string $subjectId, bool $includeSecret): null|ModerationItemDecision
    {
        $parameters = ['id' => $subjectId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')];

        $query = match ($subject) {
            EscalationSubject::ChangeRequest => sprintf(<<<'SQL'
SELECT pcr.status, pcr.reviewed_at AS decided_at, decider.id AS decider_id, decider.name AS decider_name, decider.code AS decider_code
FROM puzzle_change_request pcr
JOIN puzzle p ON p.id = pcr.puzzle_id
LEFT JOIN player decider ON decider.id = pcr.reviewed_by_id
WHERE pcr.id = :id AND %s
SQL, $includeSecret ? 'true' : PuzzleSecrecy::sqlNotSecret('p')),
            // Moderators and admins alike never get a merge request of a secret puzzle (GetPuzzleMergeRequests::byId())
            EscalationSubject::MergeRequest => sprintf(<<<'SQL'
SELECT pmr.status, pmr.reviewed_at AS decided_at, decider.id AS decider_id, decider.name AS decider_name, decider.code AS decider_code
FROM puzzle_merge_request pmr
LEFT JOIN player decider ON decider.id = pmr.reviewed_by_id
WHERE pmr.id = :id AND %s
SQL, GetPuzzleMergeRequests::sqlNoSecretPuzzle()),
            EscalationSubject::PuzzleApproval => sprintf(<<<'SQL'
SELECT CASE WHEN p.approved THEN 'approved' ELSE 'pending' END AS status, p.approved_at AS decided_at, decider.id AS decider_id, decider.name AS decider_name, decider.code AS decider_code
FROM puzzle p
LEFT JOIN player decider ON decider.id = p.approved_by_id
WHERE p.id = :id AND %s
SQL, PuzzleSecrecy::sqlNotSecret('p')),
            EscalationSubject::PuzzleBox => sprintf(<<<'SQL'
SELECT suggestion.status, suggestion.decided_at, decider.id AS decider_id, decider.name AS decider_name, decider.code AS decider_code
FROM puzzle_box_suggestion suggestion
LEFT JOIN player decider ON decider.id = suggestion.decided_by_id
WHERE suggestion.id = :id AND %s
SQL, GetPuzzleBoxSuggestions::sqlNoSecretPuzzle()),
            EscalationSubject::PuzzleBoxChange => sprintf(<<<'SQL'
SELECT box_change.status, box_change.decided_at, decider.id AS decider_id, decider.name AS decider_name, decider.code AS decider_code
FROM puzzle_box_change_request box_change
LEFT JOIN player decider ON decider.id = box_change.decided_by_id
WHERE box_change.id = :id AND %s
SQL, GetPuzzleBoxChanges::sqlNoSecretPuzzle()),
            EscalationSubject::TimeCase => throw new LogicException('Time cases are decided on cards of their own page - no presence, no refusal message from here.'),
        };

        /** @var false|array{status: string, decided_at: null|string, decider_id: null|string, decider_name: null|string, decider_code: null|string} $row */
        $row = $this->database->fetchAssociative($query, $parameters);

        if ($row === false) {
            // A new puzzle merged into another one (or removed) is no longer there - its approval page answers 404
            // too, but the reviewer who had it open learns why
            return $subject === EscalationSubject::PuzzleApproval
                ? new ModerationItemDecision(false, ModerationItemDecision::GONE, null, null, null, null)
                : null;
        }

        return new ModerationItemDecision(
            waiting: $row['status'] === PuzzleReportStatus::Pending->value,
            status: $row['status'],
            deciderId: $row['decider_id'],
            deciderName: $row['decider_name'],
            deciderCode: $row['decider_code'],
            decidedAt: $row['decided_at'] !== null ? new DateTimeImmutable($row['decided_at']) : null,
        );
    }
}
