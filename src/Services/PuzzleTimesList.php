<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetPuzzleSolvers;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PuzzleSolver;
use SpeedPuzzling\Web\Results\PuzzleSolversGroup;
use SpeedPuzzling\Web\Results\PuzzleTimesPlaces;
use SpeedPuzzling\Web\Value\PuzzleTimesFilter;

/**
 * Who stands on the list of one puzzle's times, in which order and at which place: one rule for the page
 * (Component\PuzzleTimes) and for the rows a tap adds (PuzzleTimesRowsController).
 */
readonly final class PuzzleTimesList
{
    public function __construct(
        private GetPuzzleSolvers $getPuzzleSolvers,
        private PuzzlesSorter $puzzlesSorter,
    ) {
    }

    /**
     * @param 'solo'|'duo'|'group' $category
     * @return array<PuzzleSolver|PuzzleSolversGroup>
     */
    public function attemptsOf(string $puzzleId, string $category): array
    {
        return match ($category) {
            'duo' => $this->getPuzzleSolvers->duoByPuzzleId($puzzleId),
            'group' => $this->getPuzzleSolvers->teamByPuzzleId($puzzleId),
            'solo' => $this->getPuzzleSolvers->soloByPuzzleId($puzzleId),
        };
    }

    /**
     * @param array<PuzzleSolver|PuzzleSolversGroup> $attempts
     * @param 'solo'|'duo'|'group' $category
     * @return array<string, non-empty-array<PuzzleSolver|PuzzleSolversGroup>>
     */
    public function rowsOf(array $attempts, string $category, PuzzleTimesFilter $filter, null|PlayerProfile $viewer): array
    {
        $rows = $this->narrowed($this->everybody($attempts, $filter, $viewer?->playerId), $filter, $viewer);

        return $category === 'solo' ? $rows : $this->onlyMine($rows, $filter, $viewer?->playerId);
    }

    /**
     * One row per player or pair/team, led by its fastest time, without the private players the viewer does not see. Under the
     * first tries / unboxed filter - solo, pairs and teams alike - only rows with such an attempt are left, led by it:
     * otherwise a faster other attempt becomes the visible row and the first try / unboxed time stays hidden
     *
     * @template T of PuzzleSolver|PuzzleSolversGroup
     * @param array<T> $attempts
     * @return array<string, non-empty-array<T>>
     */
    public function everybody(array $attempts, PuzzleTimesFilter $filter, null|string $viewerId): array
    {
        $attempts = match (true) {
            $filter->onlyFirstTries => $this->puzzlesSorter->sortByFirstTry($attempts),
            $filter->onlyUnboxed => $this->puzzlesSorter->sortByUnboxed($attempts),
            default => $this->puzzlesSorter->sortByFastest($attempts),
        };

        return $this->puzzlesSorter->filterOutPrivateProfiles(
            $this->puzzlesSorter->filterGroupedByAttempt(
                $this->puzzlesSorter->groupPlayers($attempts),
                $filter->onlyFirstTries,
                $filter->onlyUnboxed,
            ),
            $viewerId,
        );
    }

    /**
     * The country, and the viewer's favorites with themselves among them
     *
     * @template T of PuzzleSolver|PuzzleSolversGroup
     * @param array<string, non-empty-array<T>> $rows
     * @return array<string, non-empty-array<T>>
     */
    public function narrowed(array $rows, PuzzleTimesFilter $filter, null|PlayerProfile $viewer): array
    {
        if ($filter->country !== null) {
            $rows = $this->puzzlesSorter->filterByCountry($rows, $filter->country);
        }

        if ($filter->onlyFavoritePlayers && $viewer !== null) {
            $rows = $this->puzzlesSorter->filterByFavoritePlayers($rows, [...array_values($viewer->favoritePlayers), $viewer->playerId]);
        }

        return $rows;
    }

    /**
     * "My pairs only" / "My teams only"
     *
     * @template T of PuzzleSolver|PuzzleSolversGroup
     * @param array<string, non-empty-array<T>> $rows
     * @return array<string, non-empty-array<T>>
     */
    public function onlyMine(array $rows, PuzzleTimesFilter $filter, null|string $viewerId): array
    {
        if ($filter->onlyMyTeams === false || $viewerId === null) {
            return $rows;
        }

        return array_filter(
            $rows,
            static fn (array $grouped): bool => $grouped[0] instanceof PuzzleSolversGroup && $grouped[0]->containsPlayer($viewerId),
        );
    }

    /**
     * The viewer's own row: their own time, or the first pair/team with them in it
     *
     * @param array<string, array<PuzzleSolver|PuzzleSolversGroup>> $rows
     */
    public static function ownRowKey(array $rows, null|string $viewerId): null|string
    {
        if ($viewerId === null) {
            return null;
        }

        foreach ($rows as $rowKey => $grouped) {
            $first = $grouped[0];

            if ($first instanceof PuzzleSolver ? $first->playerId === $viewerId : $first->containsPlayer($viewerId)) {
                return $rowKey;
            }
        }

        return null;
    }

    /**
     * @param array<string, array<PuzzleSolver|PuzzleSolversGroup>> $rows
     */
    public static function placesOf(array $rows): PuzzleTimesPlaces
    {
        $ranks = [];
        $times = [];
        $position = 0;
        $rank = 0;
        $previousTime = null;

        foreach ($rows as $rowKey => $grouped) {
            $position++;
            $time = $grouped[0]->time;

            if ($position === 1 || $time !== $previousTime) {
                $rank = $position;
            }

            $ranks[$rowKey] = $rank;
            $previousTime = $time;

            // A group read model types its time as nullable, the leaderboard query only returns timed rows
            if ($time !== null) {
                $times[$time] = $time;
            }
        }

        sort($times);
        $leaderTime = $times[0] ?? null;

        // Each distinct time -> the closest faster one; tied rows share it, nobody is faster in between
        $closestFaster = [];
        foreach ($times as $index => $time) {
            $closestFaster[$time] = $times[$index - 1] ?? null;
        }

        $gapsToFaster = [];
        foreach ($rows as $rowKey => $grouped) {
            $time = $grouped[0]->time;
            $faster = $time !== null ? $closestFaster[$time] : null;

            // For rank 2 the closest faster time is the fastest one - the leader gap already says it
            if ($time !== null && $faster !== null && $faster !== $leaderTime) {
                $gapsToFaster[$rowKey] = $time - $faster;
            }
        }

        return new PuzzleTimesPlaces($ranks, $leaderTime, $gapsToFaster);
    }
}
