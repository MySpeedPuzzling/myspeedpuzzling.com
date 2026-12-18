<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * A managed round: its stopwatch, the puzzles a stopwatch start with reveal_puzzles: true would reveal now (send them
 * back as expected_round_puzzle_ids) and every puzzle with its reveal state.
 */
final class ManagedRoundResponse
{
    /** @var list<string> */
    public array $revealsOnStopwatchStart;

    /** @var list<ManagedRoundPuzzleResponse> */
    public array $puzzles;

    /**
     * @param list<string> $revealsOnStopwatchStart
     * @param list<ManagedRoundPuzzleResponse> $puzzles
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $startsAt,
        public null|int $minutesLimit,
        public string $category,
        public ManagedStopwatchResponse $stopwatch,
        array $revealsOnStopwatchStart,
        array $puzzles,
        // false = played on one of the 7 days from startsAt, which one is not known yet (a league night)
        public bool $dayKnown = true,
    ) {
        $this->revealsOnStopwatchStart = $revealsOnStopwatchStart;
        $this->puzzles = $puzzles;
    }
}
