<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * A suggested change of a box in the moderators' "Boxes" queue (GetPuzzleBoxChanges).
 */
readonly final class PuzzleBoxChangeListItem
{
    public function __construct(
        public string $id,
        public DateTimeImmutable $submittedAt,
        public string $boxName,
        public null|string $boxImage,
        // Null for an account that is gone
        public null|string $reporter,
    ) {
    }

    /**
     * @param array{id: string, submitted_at: string, box_name: string, box_image: null|string, reporter_name: null|string, reporter_code: null|string} $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            $row['id'],
            new DateTimeImmutable($row['submitted_at']),
            $row['box_name'],
            $row['box_image'],
            $row['reporter_code'] !== null ? PlayerDisplayName::of($row['reporter_name'], $row['reporter_code']) : null,
        );
    }
}
