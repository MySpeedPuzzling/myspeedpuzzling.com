<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Where a notification stands in the page it was picked for (GetNotifications::places()): the rows of one fold share a place
 */
final readonly class NotificationPlace
{
    /**
     * @param int $position 1 = the first place of the page
     * @param null|string $fold the name of the fold it belongs to ("applause-you-2026-12"): it stays the same however much comes in
     * @param int $size how many rows the fold has, those that did not come with it too
     * @param int $new how many of them are new
     * @param list<string> $ids all of them, the newest first - only on the fold's newest row
     */
    public function __construct(
        public int $position = 1,
        public null|string $fold = null,
        public int $size = 1,
        public int $new = 0,
        public array $ids = [],
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $ids = $row['fold_ids'] ?? null;

        return new self(
            is_int($row['position'] ?? null) ? $row['position'] : 1,
            is_string($row['fold'] ?? null) ? $row['fold'] : null,
            is_int($row['fold_size'] ?? null) ? $row['fold_size'] : 1,
            is_int($row['fold_new'] ?? null) ? $row['fold_new'] : 0,
            is_string($ids) ? array_values(array_filter(explode(',', trim($ids, '{}')))) : [],
        );
    }
}
