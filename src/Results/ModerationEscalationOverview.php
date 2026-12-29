<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * One "Not sure" of a moderator (docs/features/moderation-escalation.md) as a review page shows it: who passed the item
 * to the team and why, and - once an admin handed it back - who did and their note.
 */
readonly final class ModerationEscalationOverview
{
    public function __construct(
        public string $escalationId,
        public EscalationSubject $subject,
        public string $subjectId,
        public null|string $escalatedById,
        public null|string $escalatedByName,
        public null|string $escalatedByCode,
        public DateTimeImmutable $escalatedAt,
        public null|string $note,
        public null|DateTimeImmutable $returnedAt,
        public null|string $returnedByName,
        public null|string $returnNote,
        // A marked time case whose player's reply it was made on is answered (or which was marked since): nothing of it
        // concerns the case as it stands
        public bool $settled = false,
    ) {
    }

    /**
     * @param array{
     *     escalation_id: string,
     *     subject: string,
     *     subject_id: string,
     *     escalated_by_id: null|string,
     *     escalated_by_name: null|string,
     *     escalated_by_code: null|string,
     *     escalated_at: string,
     *     note: null|string,
     *     returned_at: null|string,
     *     returned_by_name: null|string,
     *     return_note: null|string,
     *     reply_settled: bool,
     *     ...
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            escalationId: $row['escalation_id'],
            subject: EscalationSubject::from($row['subject']),
            subjectId: $row['subject_id'],
            escalatedById: $row['escalated_by_id'],
            escalatedByName: $row['escalated_by_name'],
            escalatedByCode: $row['escalated_by_code'],
            escalatedAt: new DateTimeImmutable($row['escalated_at']),
            note: $row['note'],
            returnedAt: $row['returned_at'] !== null ? new DateTimeImmutable($row['returned_at']) : null,
            returnedByName: $row['returned_by_name'],
            returnNote: $row['return_note'],
            settled: $row['reply_settled'],
        );
    }

    /**
     * With the team: only an admin decides the item.
     */
    public function isOpen(): bool
    {
        return $this->returnedAt === null && $this->settled === false;
    }

    public function escalatedByLabel(): string
    {
        return PlayerDisplayName::orNull($this->escalatedByName, $this->escalatedByCode) ?? 'a former moderator';
    }
}
