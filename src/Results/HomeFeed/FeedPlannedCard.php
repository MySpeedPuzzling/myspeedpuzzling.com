<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;

/**
 * A card the planner decided on, before its rows are read in full: its template type (FeedCard::*), its rows, its
 * reason and lift (docs/features/home-feed/ranking.md). Every multi-row card sits inside one 2-hour block of one part
 * (new since the seen mark / seen before), so pages, which take whole blocks, never split one.
 */
readonly final class FeedPlannedCard
{
    /**
     * @param non-empty-list<string> $rowIds newest first
     */
    public function __construct(
        public string $type,
        public array $rowIds,
        // The newest row's moment
        public DateTimeImmutable $at,
        public string $reason,
        // Minutes the card may rise above its own moment (own/followed 120, rare 60, best 20, groups 0) - fixed, no clock
        public int $lift,
        public DateTimeImmutable $blockStart,
        // Part of the list: new since the seen mark (true), or seen before
        public bool $isNew,
        // For the diversity pass: one player's card / one puzzle's card (null on groups)
        public null|string $actorId = null,
        public null|string $puzzleId = null,
    ) {
    }

    /**
     * Where the card sorts within its part: its moment plus its lift
     */
    public function sortKey(): int
    {
        return $this->at->getTimestamp() + 60 * $this->lift;
    }

    public function firstRowId(): string
    {
        return $this->rowIds[0];
    }
}
