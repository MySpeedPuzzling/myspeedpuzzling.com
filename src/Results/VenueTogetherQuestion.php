<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * What a host reads before somebody joins a pair/team whose round is under way (VenueTeamsInPlay): who plays in it already, or
 * has finished, and who would get their time
 */
readonly final class VenueTogetherQuestion
{
    /**
     * @param string $key what the host read (the pair's entry, its time or start, and who joins) - their yes sends it back
     * @param list<string> $playing
     * @param list<string> $joining
     */
    public function __construct(
        public string $key,
        public string $round,
        public DateTimeImmutable $startedAt,
        public string $timezone,
        // Their time - null: they are still playing
        public null|int $seconds,
        public array $playing,
        public array $joining,
    ) {
    }
}
