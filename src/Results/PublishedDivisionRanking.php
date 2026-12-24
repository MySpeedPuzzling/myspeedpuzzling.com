<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\TimeGap;

/**
 * One division's own ranking on a round's published official results (PublishedRoundResults::rankingGroups(),
 * round-results.md "Divisions"): its entries in their order with their division ranks - each division its own 1st, 2nd
 * and 3rd. `division` null = the round's one ranking (no sections), or with `withoutDivision` the entries no division
 * holds, ranked by their overall place after the divisions.
 */
readonly final class PublishedDivisionRanking
{
    /**
     * @param list<PublishedRoundEntry> $entries
     */
    public function __construct(
        public null|RoundDivision $division,
        public array $entries,
        public bool $withoutDivision = false,
        // Everybody its places count, whoever the viewer is
        public int $rankedCount = 0,
    ) {
    }

    /** The place shown big on a row: the division rank inside a division's own ranking, else the official place */
    public function rankOf(PublishedRoundEntry $entry): null|int
    {
        return $this->division !== null ? $entry->divisionRank : $entry->rank;
    }

    /**
     * Who is how far behind, by entry ref: only between the entries finished within the limit - pieces placed are no time, and
     * in the extra time a new order begins (docs/features/online-competitions/extra-time.md)
     *
     * @return array<string, TimeGap>
     */
    public function gaps(): array
    {
        $seconds = [];

        foreach ($this->entries as $entry) {
            $seconds[$entry->ref->toString()] = $entry->result->inExtraTime ? null : $entry->result->seconds;
        }

        return TimeGap::listOf($seconds);
    }

    public function viewersEntry(): null|PublishedRoundEntry
    {
        return array_find($this->entries, static fn (PublishedRoundEntry $entry): bool => $entry->isViewers);
    }

    /**
     * The first `$count` rows of each ranking - the event page's "Latest results" (top 3 per division)
     *
     * @param list<self> $rankings
     * @return list<self>
     */
    public static function topOf(array $rankings, int $count): array
    {
        return array_map(
            static fn (self $ranking): self => new self($ranking->division, array_slice($ranking->entries, 0, $count), $ranking->withoutDivision, $ranking->rankedCount),
            $rankings,
        );
    }
}
