<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One brand of a moderation list's brand filter: how many items the open tab holds for it
 * (docs/features/puzzle-approvals.md "Filters").
 */
readonly final class ModerationBrandOption
{
    public function __construct(
        public string $manufacturerId,
        public string $manufacturerName,
        public int $count,
        public null|string $manufacturerLogo = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        /** @var array{manufacturer_id: string, manufacturer_name: string, manufacturer_logo: null|string, items_count: int|string} $row */
        return new self(
            manufacturerId: $row['manufacturer_id'],
            manufacturerName: $row['manufacturer_name'],
            count: (int) $row['items_count'],
            manufacturerLogo: $row['manufacturer_logo'],
        );
    }
}
