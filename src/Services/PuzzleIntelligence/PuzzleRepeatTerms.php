<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

/**
 * v11's terms about the puzzle (README "Candidate v11", RepeatRefinementModel), one definition for the fit
 * (RepeatHistory), the reconstruction and the live SQL:
 *
 * - recent: the mean ln seconds of the player's last RECENT solves of the puzzle (the personal prediction's rows)
 * - close: the days between the last two of them
 * - puzzle miss: Σ ÷ (n + KAPPA) over the clipped residuals (PlayerRepeatTerms::clipped() - RepeatResiduals' rows) of the
 *   repeats of the puzzle by every OTHER player, strictly before the solve in (solved, tracked). An aggregate only:
 *   never stored or shown per player; suspicious times are no residual at all
 */
final class PuzzleRepeatTerms
{
    public const int RECENT = 3;
    public const float KAPPA = 10.0;

    /**
     * @param list<int> $seconds the player's solves of the puzzle, oldest first
     */
    public static function recentLog(array $seconds): float
    {
        $recent = array_slice($seconds, -self::RECENT);

        return $recent === [] ? 0.0 : array_sum(array_map(static fn (int $time): float => log(max(1, $time)), $recent)) / count($recent);
    }

    public static function miss(float $sum, int $count): float
    {
        return $sum / ($count + self::KAPPA);
    }

    /**
     * The puzzle miss before each wanted repeat, from every repeat residual there is (parallel lists, any order): one
     * chronological pass per puzzle, the solver's own residuals taken out, repeats of the very same moment not seeing
     * each other.
     *
     * @param list<int> $puzzle
     * @param list<int> $player
     * @param list<float> $solved
     * @param list<float> $tracked
     * @param list<float> $residual clipped
     * @return list<float>
     */
    public static function beforeEveryRepeat(array $puzzle, array $player, array $solved, array $tracked, array $residual): array
    {
        $byPuzzle = [];

        foreach ($puzzle as $row => $index) {
            $byPuzzle[$index][] = $row;
        }

        $miss = array_fill(0, count($puzzle), 0.0);

        foreach ($byPuzzle as $rows) {
            usort($rows, static fn (int $a, int $b): int => [$solved[$a], $tracked[$a]] <=> [$solved[$b], $tracked[$b]]);
            [$sum, $count] = [0.0, 0];
            $own = [];
            $next = 0;

            foreach ($rows as $row) {
                while ($solved[$rows[$next]] < $solved[$row] || ($solved[$rows[$next]] === $solved[$row] && $tracked[$rows[$next]] < $tracked[$row])) {
                    $earlier = $rows[$next++];
                    $sum += $residual[$earlier];
                    $count++;
                    $own[$player[$earlier]] ??= [0.0, 0];
                    $own[$player[$earlier]][0] += $residual[$earlier];
                    $own[$player[$earlier]][1]++;
                }

                [$ownSum, $ownCount] = $own[$player[$row]] ?? [0.0, 0];
                $miss[$row] = self::miss($sum - $ownSum, $count - $ownCount);
            }
        }

        return array_values($miss);
    }
}
