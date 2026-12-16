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
    /** Below this many players a chart says less than the plain list */
    public const int CHART_FROM_PLAYERS = 5;

    public const int MAX_COLUMNS = 24;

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

        $own = $best[$playerId]->time;
        $times = array_values(array_map(static fn (PuzzleSolver $solver): int => $solver->time, $best));
        sort($times);
        $faster = array_filter($times, static fn (int $time): bool => $time < $own);

        return new RecapBoard(
            rank: count($faster) + 1,
            total: count($times),
            seconds: $own,
            slowerPlayers: count(array_filter($times, static fn (int $time): bool => $time > $own)),
            secondsToNextPlace: $faster === [] ? null : $own - max($faster),
            columns: self::columns($times, $own),
            people: self::people($best, $playerId, $followedPlayerIds),
        );
    }

    /**
     * @param list<int> $times ascending
     * @return list<RecapBoardColumn>
     */
    private static function columns(array $times, int $own): array
    {
        $total = count($times);

        if ($total < self::CHART_FROM_PLAYERS) {
            return [];
        }

        $from = $times[0];
        $to = max($times[(int) floor(($total - 1) * self::CHART_SHARE)], $from + 1);
        $count = max(8, min(self::MAX_COLUMNS, (int) ceil(sqrt($total) * 2)));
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
        $followed = array_values(array_filter(
            array_diff_key(array_intersect_key($best, array_flip($followedPlayerIds)), [$playerId => true]),
        ));
        usort($followed, static fn (PuzzleSolver $a, PuzzleSolver $b): int => [abs($a->time - $own), $a->playerId] <=> [abs($b->time - $own), $b->playerId]);

        $people = [$best[$playerId], ...array_slice($followed, 0, self::MAX_PEOPLE - 1)];
        usort($people, static fn (PuzzleSolver $a, PuzzleSolver $b): int => [$a->time, $a->playerId !== $playerId, $a->playerId] <=> [$b->time, $b->playerId !== $playerId, $b->playerId]);

        return array_map(static fn (PuzzleSolver $solver): RecapBoardPerson => new RecapBoardPerson(
            playerId: $solver->playerId,
            name: $solver->playerName,
            code: $solver->playerCode,
            avatar: $solver->playerAvatar,
            seconds: $solver->time,
            isPlayer: $solver->playerId === $playerId,
        ), $people);
    }
}
