<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * A line of points as RankingSettlement reads it: what is known about who it is, and whose it is so far.
 */
final readonly class RankingKnownLine
{
    /**
     * @param null|string $personId null = it waits, or it is new
     * @param bool $renamed its name changed since its person was found
     * @param bool $moved it is of another event or day since then (a corrected list)
     */
    public function __construct(
        public RankingEvidence $evidence,
        public null|string $personId = null,
        public null|RankingMatch $match = null,
        public bool $renamed = false,
        public bool $moved = false,
        public null|string $maybePersonId = null,
    ) {
    }
}
