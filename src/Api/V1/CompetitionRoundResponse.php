<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class CompetitionRoundResponse
{
    /** @var array<CompetitionRoundPuzzleResponse> */
    public array $puzzles;

    /**
     * @param array<CompetitionRoundPuzzleResponse> $puzzles
     */
    public function __construct(
        public string $id,
        public string $name,
        public null|string $startsAt,
        // null = no limit given (CompetitionRound::$minutesLimit)
        public null|int $minutesLimit,
        public string $category,
        array $puzzles,
        // false = played on one of the 7 days from startsAt, which one is not known yet (a league night)
        public bool $dayKnown = true,
    ) {
        $this->puzzles = $puzzles;
    }
}
