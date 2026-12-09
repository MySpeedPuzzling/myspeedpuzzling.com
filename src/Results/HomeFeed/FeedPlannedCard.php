<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;

/**
 * A card the planner decided on, before its rows are read in full: its template type (FeedCard::*), its rows, its reason
 * (docs/features/home-feed/ranking.md). It sits at the moment of its newest row; pages are a keyset over (at, first row
 * id) of the planned cards.
 */
readonly final class FeedPlannedCard
{
    /**
     * @param non-empty-list<string> $rowIds newest first
     */
    public function __construct(
        public string $type,
        public array $rowIds,
        // The newest row's moment - where the card sits
        public DateTimeImmutable $at,
        // The oldest row's moment - how far back the page's rows are read
        public DateTimeImmutable $oldestAt,
        public string $reason,
        public null|string $actorId = null,
        public null|string $puzzleId = null,
    ) {
    }

    public function firstRowId(): string
    {
        return $this->rowIds[0];
    }

    /**
     * Is the card below the keyset (`at`, `id`) - strictly older, or as old with a smaller first row id
     */
    public function isBelow(DateTimeImmutable $at, string $id): bool
    {
        return [$this->at, $this->firstRowId()] < [$at, $id];
    }
}
