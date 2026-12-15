<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Value\LastSolve;
use SpeedPuzzling\Web\Value\PastRepeat;

/**
 * One player's boxed solo solves in the (solved, tracked) order, as v13 reads them - the same walk for the daily fit, the
 * live readers and the reconstruction: ask about a solve (last(), known()), then add() it.
 *
 * Known then (v12's rule, OwnRecord): an earlier solve counts when it lies strictly before in (solved, tracked) AND was
 * recorded no later. A repeat without both predictions (v12's and v7's) is no past repeat, but it is the puzzle's last solve.
 */
final class UsualChangeHistory
{
    /** @var array<string, list<array{0: float, 1: float, 2: int}>> puzzle => solved, tracked, seconds */
    private array $solves = [];

    /** @var array{0: list<PastRepeat>, 1: list<PastRepeat>} gaps under / from UsualChange::LONG_GAP_DAYS */
    private array $repeats = [[], []];

    /**
     * Null = a first try, as far as was known then. $now = where the gap ends when there is no moment to look back from
     * (INF, INF: everything stored counts) - a solve dated later than now is 0 days ago.
     */
    public function last(string $puzzle, float $solved, float $tracked, null|float $now = null): null|LastSolve
    {
        $last = null;
        $count = 0;

        foreach ($this->solves[$puzzle] ?? [] as $solve) {
            if ($solve[1] <= $tracked && [$solve[0], $solve[1]] < [$solved, $tracked]) {
                $last = $solve;
                $count++;
            }
        }

        return $last !== null ? new LastSolve($last[2], max(0.0, (($now ?? $solved) - $last[0]) / 86400), $count) : null;
    }

    /**
     * @return list<PastRepeat> newest first
     */
    public function known(LastSolve $last, float $solved, float $tracked): array
    {
        $repeats = $this->repeats[(int) UsualChange::isLong(UsualChange::kind($last->gapDays, $last->solves))];
        $known = [];

        for ($i = count($repeats) - 1; $i >= 0 && count($known) < UsualChange::REPEATS; $i--) {
            if ($repeats[$i]->tracked <= $tracked && [$repeats[$i]->solved, $repeats[$i]->tracked] < [$solved, $tracked]) {
                $known[] = $repeats[$i];
            }
        }

        return $known;
    }

    public function add(string $puzzle, int $seconds, float $solved, float $tracked, null|int $v12, null|int $v7): void
    {
        $last = $this->last($puzzle, $solved, $tracked);

        if ($last !== null && $v12 !== null && $v12 > 0 && $v7 !== null) {
            $kind = UsualChange::kind($last->gapDays, $last->solves);
            $this->repeats[(int) UsualChange::isLong($kind)][] = new PastRepeat(
                $kind,
                UsualChange::change($seconds, $last->seconds),
                UsualChange::change($v12, $last->seconds),
                UsualChange::clippedMiss(log($seconds / $v12)),
                $solved,
                $tracked,
            );
        }

        $this->solves[$puzzle][] = [$solved, $tracked, $seconds];
    }
}
