<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * What LeaguePuzzlePlanner fills (docs/features/leagues/puzzle-plan.md "The algorithm"): the open places (a team on a
 * night), the copies of every puzzle on every night with how many of them fixed places take already, and the puzzles
 * each team had or keeps. Plain ids - no entity, no clock, no reading.
 */
final readonly class LeaguePuzzlePlanProblem
{
    /**
     * @param list<string> $puzzles in the set's order
     * @param list<array{team: string, night: string}> $open in the order they matter (the first night first), each pair once
     * @param array<string, array<string, int>> $copies night => puzzle => copies on the tables that night
     * @param array<string, array<string, int>> $taken night => puzzle => copies the fixed places use
     * @param array<string, list<string>> $had team => the puzzles of its fixed places (played, kept, missed)
     */
    public function __construct(
        public array $puzzles,
        public array $open,
        public array $copies,
        public array $taken = [],
        public array $had = [],
    ) {
    }
}
