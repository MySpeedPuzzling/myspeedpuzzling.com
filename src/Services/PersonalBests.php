<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\SolvedPuzzle;

/**
 * Which of a player's results are a personal best: faster than every other counted time of the same people on the same
 * puzzle, at least one of them earlier - a first time beats nothing. The rule of the result page
 * (Recap\RecapHeroBuilder), for a whole list at once and without a query of its own.
 *
 * Never a result without a time (relax, unfinished, a relay's) nor one that still needs verification - and those are
 * compared with nothing.
 */
readonly final class PersonalBests
{
    /** @var array<string, true> */
    private array $timeIds;

    /**
     * @param iterable<SolvedPuzzle> $attempts every attempt the player has, whatever a filter shows of them
     */
    public function __construct(iterable $attempts = [])
    {
        /** @var array<string, non-empty-list<SolvedPuzzle>> $counted */
        $counted = [];

        foreach ($attempts as $attempt) {
            if ($attempt->time !== null && $attempt->suspicious === false) {
                // A pair or team nobody gave an id is compared with nothing
                $people = $attempt->players === null ? 'solo' : ($attempt->teamId ?? $attempt->timeId);
                $counted[$attempt->puzzleId . '|' . $people][] = $attempt;
            }
        }

        $timeIds = [];

        foreach ($counted as $times) {
            usort($times, static fn (SolvedPuzzle $a, SolvedPuzzle $b): int => [$a->time, $a->timeId] <=> [$b->time, $b->timeId]);
            $best = $times[0];

            // The same time twice is nobody's record, and what they call their first try beat nothing before it
            if (!isset($times[1]) || $times[1]->time === $best->time || $best->firstAttempt) {
                continue;
            }

            foreach ($times as $other) {
                if ($other !== $best && self::isEarlier($other, $best)) {
                    $timeIds[$best->timeId] = true;

                    break;
                }
            }
        }

        $this->timeIds = $timeIds;
    }

    public function includes(SolvedPuzzle $result): bool
    {
        return isset($this->timeIds[$result->timeId]);
    }

    private static function isEarlier(SolvedPuzzle $a, SolvedPuzzle $b): bool
    {
        return [$a->finishedAt ?? $a->trackedAt, $a->trackedAt, $a->timeId] < [$b->finishedAt ?? $b->trackedAt, $b->trackedAt, $b->timeId];
    }
}
