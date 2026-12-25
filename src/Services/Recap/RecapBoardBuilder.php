<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Recap;

use SpeedPuzzling\Web\Results\PuzzleSolver;
use SpeedPuzzling\Web\Results\PuzzleSolversGroup;
use SpeedPuzzling\Web\Results\RecapBoard;
use SpeedPuzzling\Web\Results\RecapBoardColumn;
use SpeedPuzzling\Web\Results\RecapBoardPerson;

/**
 * Turns a puzzle's solo times into the small board of the result page (docs/features/result-page.md). The pool is the
 * one GetRanking counts, so the place here never differs from the place at the top of the page: one best time per
 * registered player, above 0 s, private players only where the viewer may see them, the player themselves always.
 * Blocked players and times that need verification never arrive here (GetPuzzleSolvers).
 */
final class RecapBoardBuilder
{
    /** The small picture over the place at the top of the page */
    public const int COLUMNS = 14;

    /** The slowest few times would squeeze everybody else together: they share the last column */
    private const float CHART_SHARE = 0.96;

    public const int MAX_PEOPLE = 8;

    /**
     * @param array<PuzzleSolver|PuzzleSolversGroup> $solvers
     * @param list<string> $followedPlayerIds
     */
    public static function build(array $solvers, string $playerId, array $followedPlayerIds): null|RecapBoard
    {
        /** @var array<string, PuzzleSolver> $best */
        $best = [];

        foreach ($solvers as $solver) {
            if (!$solver instanceof PuzzleSolver || $solver->time <= 0 || ($solver->isPrivate && $solver->playerId !== $playerId)) {
                continue;
            }

            if (!isset($best[$solver->playerId]) || $solver->time < $best[$solver->playerId]->time) {
                $best[$solver->playerId] = $solver;
            }
        }

        if (!isset($best[$playerId])) {
            return null;
        }

        return self::board(
            array_values(array_map(static fn (PuzzleSolver $solver): int => $solver->time, $best)),
            $best[$playerId]->time,
            self::people($best, $playerId, $followedPlayerIds),
        );
    }

    /**
     * The same for a pair or a team among all pairs or teams of the puzzle: one best time per saved team, a line-up
     * without one stands for itself. Nobody is named - a time is all there is to see.
     *
     * @param array<PuzzleSolver|PuzzleSolversGroup> $groups
     */
    public static function buildForGroup(array $groups, string $timeId, string $playerId): null|RecapBoard
    {
        /** @var array<string, int> $best */
        $best = [];
        $own = null;

        foreach ($groups as $group) {
            if (!$group instanceof PuzzleSolversGroup || $group->time === null || $group->time <= 0) {
                continue;
            }

            // Left out on the puzzle's page too (PuzzlesSorter::filterOutPrivateProfiles()): everybody in it is private
            if (self::isHiddenGroup($group, $playerId)) {
                continue;
            }

            $key = $group->teamId ?? $group->timeId;
            $best[$key] = min($best[$key] ?? $group->time, $group->time);

            if ($group->timeId === $timeId) {
                $own = $key;
            }
        }

        return $own === null ? null : self::board(array_values($best), $best[$own], []);
    }

    private static function isHiddenGroup(PuzzleSolversGroup $group, string $playerId): bool
    {
        foreach ($group->players as $player) {
            if (!$player->isPrivate || $player->playerId === $playerId) {
                return false;
            }
        }

        return $group->players !== [];
    }

    /**
     * @param non-empty-list<int> $times
     * @param list<RecapBoardPerson> $people
     */
    private static function board(array $times, int $own, array $people): RecapBoard
    {
        sort($times);
        $faster = array_filter($times, static fn (int $time): bool => $time < $own);

        return new RecapBoard(
            rank: count($faster) + 1,
            total: count($times),
            seconds: $own,
            slowerPlayers: count(array_filter($times, static fn (int $time): bool => $time > $own)),
            secondsToNextPlace: $faster === [] ? null : $own - max($faster),
            field: RecapFieldBuilder::build($times, $own),
            people: $people,
        );
    }

    /**
     * @param list<int> $times ascending
     * @return list<RecapBoardColumn>
     */
    public static function columns(array $times, int $own): array
    {
        $total = count($times);

        if ($total < RecapFieldBuilder::FROM_PLAYERS) {
            return [];
        }

        $from = $times[0];
        $to = max($times[(int) floor(($total - 1) * self::CHART_SHARE)], $from + 1);
        $count = self::COLUMNS;
        $width = ($to - $from) / $count;
        $column = static fn (int $time): int => min($count - 1, (int) floor(($time - $from) / $width));
        $players = array_fill(0, $count, 0);

        foreach ($times as $time) {
            $players[$column($time)]++;
        }

        $columns = [];

        foreach ($players as $index => $inColumn) {
            $columns[] = new RecapBoardColumn(
                fromSeconds: (int) round($from + $index * $width),
                toSeconds: $index === $count - 1 ? $times[$total - 1] : (int) round($from + ($index + 1) * $width),
                players: $inColumn,
                hasPlayer: $column($own) === $index,
            );
        }

        return $columns;
    }

    /**
     * The player with the closest of those they follow on both sides - never a long list
     *
     * @param array<string, PuzzleSolver> $best
     * @param list<string> $followedPlayerIds
     * @return list<RecapBoardPerson>
     */
    private static function people(array $best, string $playerId, array $followedPlayerIds): array
    {
        $own = $best[$playerId]->time;
        $followed = array_values(
            array_diff_key(array_intersect_key($best, array_flip($followedPlayerIds)), [$playerId => true]),
        );
        usort($followed, static fn (PuzzleSolver $a, PuzzleSolver $b): int => [abs($a->time - $own), $a->playerId] <=> [abs($b->time - $own), $b->playerId]);

        $people = [$best[$playerId], ...array_slice($followed, 0, self::MAX_PEOPLE - 1)];
        usort($people, static fn (PuzzleSolver $a, PuzzleSolver $b): int => [$a->time, $a->playerId !== $playerId, $a->playerId] <=> [$b->time, $b->playerId !== $playerId, $b->playerId]);

        return array_map(static fn (PuzzleSolver $solver): RecapBoardPerson => new RecapBoardPerson(
            playerId: $solver->playerId,
            name: $solver->playerName,
            code: $solver->playerCode,
            avatar: $solver->playerAvatar,
            country: $solver->playerCountry,
            seconds: $solver->time,
            isPlayer: $solver->playerId === $playerId,
        ), $people);
    }
}
