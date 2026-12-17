<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * A person of the ranking as RankingSettlement reads them.
 */
final readonly class RankingKnownPerson
{
    public function __construct(
        public string $nameKey,
        public null|string $playerId = null,
        public bool $accountByOrganiser = false,
    ) {
    }
}
