<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PuzzleBoxChangeListItem;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * Suggested changes of boxes in the moderators' "Boxes" queue. One whose box or puzzles hold a puzzle a competition keeps
 * secret waits unseen for the reveal - in the list, in the number, on its page and beside the others of the box.
 */
readonly final class GetPuzzleBoxChanges
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * For `puzzle_box_change_request box_change`; bind :now. PuzzleBoxChangeRequests::assertNothingSecret() is the same for
     * the decision.
     */
    public static function sqlNoSecretPuzzle(): string
    {
        $secret = PuzzleSecrecy::sqlSecret('secret_p');

        return <<<SQL
NOT EXISTS (
    SELECT 1
    FROM (
        SELECT box_item.puzzle_id AS id FROM puzzle_box_item box_item WHERE box_item.puzzle_box_id = box_change.puzzle_box_id
        UNION ALL
        SELECT (added.place ->> 'puzzleId')::uuid FROM jsonb_array_elements(box_change.puzzles_to_add) AS added(place)
        UNION ALL
        SELECT removed.id::uuid FROM jsonb_array_elements_text(box_change.puzzles_to_remove) AS removed(id)
    ) member
    LEFT JOIN puzzle_redirect merged ON merged.old_puzzle_id = member.id
    JOIN puzzle secret_p ON secret_p.id IN (member.id, merged.survivor_puzzle_id)
    WHERE {$secret}
)
SQL;
    }

    public function countPending(): int
    {
        $count = $this->database->fetchOne(
            'SELECT count(*) FROM puzzle_box_change_request box_change WHERE box_change.status = :pending AND ' . self::sqlNoSecretPuzzle(),
            ['pending' => PuzzleReportStatus::Pending->value, 'now' => $this->now()],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @return list<PuzzleBoxChangeListItem> The oldest first
     */
    public function pending(int $limit, int $offset = 0): array
    {
        $noSecretPuzzle = self::sqlNoSecretPuzzle();
        /** @var list<array{id: string, submitted_at: string, box_name: string, box_image: null|string, reporter_name: null|string, reporter_code: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT box_change.id, box_change.submitted_at, COALESCE(box.name, box_change.box_name) AS box_name, box.image AS box_image,
    reporter.name AS reporter_name, reporter.code AS reporter_code
FROM puzzle_box_change_request box_change
LEFT JOIN puzzle_box box ON box.id = box_change.puzzle_box_id
LEFT JOIN player reporter ON reporter.id = box_change.reporter_id
WHERE box_change.status = :pending AND {$noSecretPuzzle}
ORDER BY box_change.submitted_at, box_change.id
LIMIT {$limit} OFFSET {$offset}
SQL, ['pending' => PuzzleReportStatus::Pending->value, 'now' => $this->now()]);

        return array_map(PuzzleBoxChangeListItem::fromDatabaseRow(...), $rows);
    }

    /**
     * Waiting or decided.
     */
    public function isShown(string $changeRequestId): bool
    {
        return Uuid::isValid($changeRequestId) && $this->database->fetchOne(
            'SELECT 1 FROM puzzle_box_change_request box_change WHERE box_change.id = :id AND ' . self::sqlNoSecretPuzzle(),
            ['id' => $changeRequestId, 'now' => $this->now()],
        ) !== false;
    }

    /**
     * @return list<string> Ids of what waits for this box and may be seen
     */
    public function shownPendingOf(string $boxId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT box_change.id FROM puzzle_box_change_request box_change WHERE box_change.puzzle_box_id = :boxId AND box_change.status = :pending AND ' . self::sqlNoSecretPuzzle(),
            ['boxId' => $boxId, 'pending' => PuzzleReportStatus::Pending->value, 'now' => $this->now()],
        );

        return $ids;
    }

    /**
     * When a moderator last moved a part of this box into a box of its own, null = not since then.
     */
    public function splitSince(string $boxId, DateTimeImmutable $since): null|DateTimeImmutable
    {
        $splitAt = $this->database->fetchOne(
            "SELECT max(decided_at) FROM puzzle_moderation_decision WHERE action = :split AND details ->> 'boxId' = :boxId AND decided_at >= :since",
            ['split' => PuzzleModerationAction::BoxSplit->value, 'boxId' => strtolower($boxId), 'since' => $since->format('Y-m-d H:i:s')],
        );

        return is_string($splitAt) ? new DateTimeImmutable($splitAt) : null;
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
