<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\RelaxPuzzleSolve;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * "Solved in relax mode" on a puzzle page tab (docs/features/relax-solves.md "Puzzle page, who solved it relaxed"): one
 * row per player or exact pair/team - the same key as a ranked row (PuzzlesSorter::groupPlayers()) - whoever solved it
 * relaxed, a ranked row of theirs or not (Jan 2026-12-06: listed in both places). Newest solve first, undated last;
 * within a row the newest solve leads. The puzzle page's filters apply as they apply to the ranked rows.
 */
readonly final class RelaxSolvesBoard
{
    /**
     * @param list<RelaxPuzzleSolve> $solves of one tab (solo, pairs or teams), newest first
     * @param null|list<string> $favoritePlayers the "favorites only" filter (the viewer included), null = off
     * @return array<string, non-empty-list<RelaxPuzzleSolve>>
     */
    public function rows(
        array $solves,
        null|string $viewerId,
        bool $onlyFirstTries = false,
        bool $onlyUnboxed = false,
        null|CountryCode $country = null,
        null|array $favoritePlayers = null,
        bool $onlyMyTeams = false,
    ): array {
        $grouped = [];

        foreach ($solves as $solve) {
            $grouped[self::keyOf($solve)][] = $solve;
        }

        $rows = [];

        foreach ($grouped as $key => $row) {
            usort($row, self::compare(...));

            // A first try / unboxed filter keeps the rows with such a solve
            if ($onlyFirstTries && self::any($row, static fn (RelaxPuzzleSolve $solve): bool => $solve->firstAttempt) === false) {
                continue;
            }

            if ($onlyUnboxed && self::any($row, static fn (RelaxPuzzleSolve $solve): bool => $solve->unboxed) === false) {
                continue;
            }

            $lead = $row[0];

            if (self::isShownTo($lead, $viewerId) === false) {
                continue;
            }

            if ($country !== null && self::isFrom($lead, $country) === false) {
                continue;
            }

            if ($favoritePlayers !== null && $favoritePlayers !== [] && self::hasAnyOf($lead, $favoritePlayers) === false) {
                continue;
            }

            if ($onlyMyTeams && ($lead->isSolo() || $lead->containsPlayer($viewerId) === false)) {
                continue;
            }

            $rows[$key] = $row;
        }

        uasort($rows, static fn (array $a, array $b): int => self::compare($a[0], $b[0]));

        return $rows;
    }

    /**
     * The key of a ranked row of the same people: the player id (solo), the sorted people of the pair/team (PuzzlesSorter)
     */
    public static function keyOf(RelaxPuzzleSolve $solve): string
    {
        if ($solve->isSolo()) {
            return $solve->players[0]->playerId ?? $solve->timeId;
        }

        return PuzzlesSorter::puzzlersIdentification($solve->players);
    }

    /**
     * Newest first by the day it was solved; a solve without a date after every dated one
     */
    private static function compare(RelaxPuzzleSolve $a, RelaxPuzzleSolve $b): int
    {
        if ($a->finishedAt === null || $b->finishedAt === null) {
            $undated = ($a->finishedAt === null) <=> ($b->finishedAt === null);

            if ($undated !== 0) {
                return $undated;
            }
        }

        return $b->finishedAt <=> $a->finishedAt
            ?: $b->trackedAt <=> $a->trackedAt
            ?: $b->timeId <=> $a->timeId;
    }

    /**
     * @param non-empty-list<RelaxPuzzleSolve> $row
     * @param callable(RelaxPuzzleSolve): bool $matches
     */
    private static function any(array $row, callable $matches): bool
    {
        foreach ($row as $solve) {
            if ($matches($solve)) {
                return true;
            }
        }

        return false;
    }

    /**
     * PuzzlesSorter::filterOutPrivateProfiles(): solo - not a private player unless it is the viewer; pair/team - unless
     * every member is private and the viewer is none of them (a guest or an anonymous slot is not private)
     */
    private static function isShownTo(RelaxPuzzleSolve $solve, null|string $viewerId): bool
    {
        foreach ($solve->players as $player) {
            if ($player->isPrivate === false || ($viewerId !== null && $player->playerId === $viewerId)) {
                return true;
            }
        }

        return false;
    }

    private static function isFrom(RelaxPuzzleSolve $solve, CountryCode $country): bool
    {
        foreach ($solve->players as $player) {
            if ($player->playerCountry === $country) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $playerIds
     */
    private static function hasAnyOf(RelaxPuzzleSolve $solve, array $playerIds): bool
    {
        foreach ($solve->players as $player) {
            if ($player->playerId !== null && in_array($player->playerId, $playerIds, true)) {
                return true;
            }
        }

        return false;
    }
}
