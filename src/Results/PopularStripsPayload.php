<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PopularChipKind;

/**
 * The cached strips (`popular_strips_v1`), computed with the week ranking - a few more items than shown, so the
 * read-time guard dropping one still fills the strip. Read through PopularPuzzles into PopularStrips.
 */
readonly final class PopularStripsPayload
{
    /**
     * @param list<array{event: PopularEvent, players: int, puzzles: list<array{puzzleId: string, players: int}>}> $events
     * @param list<array{puzzleId: string, players: int, kind: PopularChipKind}> $rising
     * @param list<array{puzzleId: string, players: int}> $newInCatalogue
     * @param list<array{puzzleId: string, players: int}> $mostWanted
     * @param array<string, PuzzleOverview> $overviews
     */
    public function __construct(
        public DateTimeImmutable $computedAt,
        public array $events,
        public array $rising,
        public array $newInCatalogue,
        public array $mostWanted,
        public array $overviews,
    ) {
    }

    /**
     * @return list<string>
     */
    public function puzzleIds(): array
    {
        return array_keys($this->overviews);
    }

    /**
     * @return list<PopularEvent>
     */
    public function eventsNamed(): array
    {
        return array_map(static fn (array $event): PopularEvent => $event['event'], $this->events);
    }
}
