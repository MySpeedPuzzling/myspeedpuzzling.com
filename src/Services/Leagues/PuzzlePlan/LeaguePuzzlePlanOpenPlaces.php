<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;

/**
 * Which empty places "Fill" can give a puzzle: one the team has not had, with a copy to spare on the night. Night after
 * night the most that fit at once (augmenting paths over the copies), everything planned stays - what
 * LeaguePuzzlePlanner reaches at least, and nothing exactly when it would place nobody. Pure and quick, so the page can
 * ask on every view.
 */
final class LeaguePuzzlePlanOpenPlaces
{
    /**
     * @param array<string, array<string, int>> $used "tables key|set key" => puzzle id => copies in use
     *
     * @return array<string, true> "team id|week id" of the places that can be filled
     */
    public static function thatCanBeFilled(LeaguePuzzlePlan $plan, array $used): array
    {
        $had = [];
        /** @var array<string, array<string, array{team: string, week: string, puzzles: list<string>}>> $nights */
        $nights = [];
        $free = [];
        $startsAt = [];

        foreach ($plan->teams as $team) {
            $had[$team->id] = array_fill_keys($team->alsoHad, true);

            foreach ($team->cells as $weekId => $cell) {
                if ($cell->puzzleId !== null) {
                    $had[$team->id][$cell->puzzleId] = true;
                }

                if ($cell->isOpen() === false || $cell->state->isOnTheNight() === false) {
                    continue;
                }

                $night = $plan->nights[$cell->roundId];
                $tables = $night->tablesKey . '|' . $plan->setKey($team->divisionId);
                $startsAt[$tables] = $night->startsAt;
                $nights[$tables][$team->id . '|' . $weekId] = ['team' => $team->id, 'week' => (string) $weekId, 'puzzles' => []];

                foreach ($plan->setOf($team)->puzzles as $puzzle) {
                    $free[$tables][$puzzle->id] ??= $puzzle->copies - ($used[$tables][$puzzle->id] ?? 0);
                }
            }
        }

        uksort($nights, static fn (string $one, string $other): int => $startsAt[$one] <=> $startsAt[$other]);
        $fillable = [];

        foreach ($nights as $tables => $places) {
            $copies = array_filter($free[$tables] ?? [], static fn (int $left): bool => $left > 0);

            foreach ($places as $key => $place) {
                $places[$key]['puzzles'] = array_values(array_filter(array_map(strval(...), array_keys($copies)), static fn (string $id): bool => !isset($had[$place['team']][$id])));
            }

            /** @var array<string, array<int, string>> $placesOf puzzle id => places that take a copy */
            $placesOf = [];

            foreach (array_keys($places) as $key) {
                $tried = [];
                self::seat((string) $key, $places, $copies, $placesOf, $tried);
            }

            foreach ($placesOf as $puzzleId => $taken) {
                foreach ($taken as $key) {
                    $fillable[$key] = true;
                    $had[$places[$key]['team']][(string) $puzzleId] = true;
                }
            }
        }

        return $fillable;
    }

    /**
     * Gives the place a copy - a free one, else one whose place can take another puzzle.
     *
     * @param array<string, array{team: string, week: string, puzzles: list<string>}> $places
     * @param array<string, int> $copies
     * @param array<string, array<int, string>> $placesOf
     * @param array<string, true> $tried
     */
    private static function seat(string $key, array $places, array $copies, array &$placesOf, array &$tried): bool
    {
        foreach ($places[$key]['puzzles'] as $puzzleId) {
            if (isset($tried[$puzzleId])) {
                continue;
            }

            $tried[$puzzleId] = true;

            if (count($placesOf[$puzzleId] ?? []) < $copies[$puzzleId]) {
                $placesOf[$puzzleId][] = $key;

                return true;
            }

            foreach ($placesOf[$puzzleId] as $index => $other) {
                if (self::seat($other, $places, $copies, $placesOf, $tried)) {
                    // The other place has moved on, its copy is free
                    $placesOf[$puzzleId][$index] = $key;

                    return true;
                }
            }
        }

        return false;
    }
}
