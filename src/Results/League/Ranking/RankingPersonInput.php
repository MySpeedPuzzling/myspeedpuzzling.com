<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

readonly final class RankingPersonInput
{
    /**
     * @param list<RankingLineInput> $lines
     */
    public function __construct(
        public string $personId,
        public array $lines,
    ) {
    }
}
