<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Value\PredictionInputSolve;

/**
 * v10's player terms (README "Candidate v10", RepeatCorrectionModel::BIAS / LONG), one definition for the fit
 * (RepeatHistory), the reconstruction (PredictionReconstructor) and the live SQL (StatisticalInputsSql::
 * playerTermColumns() - the same rule in SQL):
 *
 * - bias: the shrunk mean of the player's last WINDOW clipped repeat residuals, Σ ÷ (n + KAPPA)
 * - long miss: the shrunk mean of the clipped residuals of all their repeats that came LONG_BREAK_DAYS or more after the
 *   previous solve of that puzzle, Σ ÷ (n + KAPPA)
 *
 * A residual = ln(seconds ÷ the stored statistical centre) of a repeat with a stored personal prediction (RepeatResiduals'
 * rows), clipped at ±1. Only repeats strictly before the solve in (solved, tracked) count - solves of the very same moment
 * do not see each other (RepeatResiduals::beforeEverySolve()'s rule). Feed it in that order: before() for every solve,
 * then add() for a repeat residual.
 */
final class PlayerRepeatTerms
{
    public const int WINDOW = RepeatResiduals::WINDOW;
    public const int LONG_BREAK_DAYS = 60;
    public const float KAPPA = 5.0;
    public const float CLIP = 1.0;

    /** @var list<float> the last WINDOW clipped residuals, oldest first */
    private array $recent = [];
    /** The running sum and count of the clipped residuals after long breaks (added oldest first - array_sum's order) */
    private float $longSum = 0.0;
    private int $longCount = 0;
    /** @var list<array{0: float, 1: float, 2: float, 3: bool}> solved, tracked, clipped residual, after a long break */
    private array $pending = [];

    /**
     * @return array{0: float, 1: float} bias, long miss - from the residuals strictly before ($solved, $tracked)
     */
    public function before(float $solved, float $tracked): array
    {
        $kept = [];

        foreach ($this->pending as $entry) {
            if ($entry[0] < $solved || ($entry[0] == $solved && $entry[1] < $tracked)) {
                $this->recent[] = $entry[2];

                if (count($this->recent) > self::WINDOW) {
                    array_shift($this->recent);
                }

                if ($entry[3]) {
                    $this->longSum += $entry[2];
                    $this->longCount++;
                }
            } else {
                $kept[] = $entry;
            }
        }

        $this->pending = $kept;

        return [self::shrunkMean($this->recent), $this->longSum / ($this->longCount + self::KAPPA)];
    }

    /**
     * @param null|float $previousSolved the moment of the player's previous qualifying solve of the puzzle (null = none)
     */
    public function add(float $solved, float $tracked, int $seconds, int $predictedSeconds, null|float $previousSolved): void
    {
        $this->pending[] = [$solved, $tracked, self::clipped($seconds, $predictedSeconds), self::isLongBreak($solved, $previousSolved)];
    }

    /**
     * The terms before every solve of a player, in one pass (the reconstruction): a residual row = a qualifying solve with
     * a stored personal prediction (RepeatResiduals::beforeEverySolve()' rows), its previous solve = the player's previous
     * qualifying solve of the puzzle in the insights order (RepeatHistory's LAG).
     *
     * @param list<PredictionInputSolve> $solves the player's solves in the insights order (solved, tracked, id)
     * @return array<string, array{0: float, 1: float}> solve id => bias, long miss
     */
    public static function beforeEverySolve(array $solves): array
    {
        $terms = new self();
        $lastOfPuzzle = [];
        $before = [];

        foreach ($solves as $solve) {
            $before[$solve->id] = $terms->before($solve->solved, $solve->tracked);

            if ($solve->qualifying === false) {
                continue;
            }

            if ($solve->seconds > 0 && $solve->storedPersonalPredictionSeconds !== null && $solve->storedPersonalPredictionSeconds > 0) {
                $terms->add($solve->solved, $solve->tracked, $solve->seconds, $solve->storedPersonalPredictionSeconds, $lastOfPuzzle[$solve->puzzleId] ?? null);
            }

            $lastOfPuzzle[$solve->puzzleId] = $solve->solved;
        }

        return $before;
    }

    /**
     * The bias from the player's last WINDOW residuals (RepeatResiduals::fromJson(), oldest first) - the live readers'.
     *
     * @param list<float> $residuals
     */
    public static function bias(array $residuals): float
    {
        return self::shrunkMean(array_map(static fn (float $residual): float => max(-self::CLIP, min(self::CLIP, $residual)), array_slice($residuals, -self::WINDOW)));
    }

    /**
     * The long miss from the [seconds, stored centre] pairs of StatisticalInputsSql::repeatLongMissColumn() (oldest first);
     * null = no such column (a statement that did not ask for it).
     */
    public static function longMissFromJson(mixed $json): null|float
    {
        if ($json === null) {
            return 0.0;
        }

        if (!is_string($json)) {
            return null;
        }

        return self::shrunkMean(array_map(
            static fn (float $residual): float => max(-self::CLIP, min(self::CLIP, $residual)),
            RepeatResiduals::fromJson($json),
        ));
    }

    public static function clipped(int $seconds, int $predictedSeconds): float
    {
        return max(-self::CLIP, min(self::CLIP, RepeatResiduals::residual($seconds, $predictedSeconds)));
    }

    public static function isLongBreak(float $solved, null|float $previousSolved): bool
    {
        return $previousSolved !== null && $solved - $previousSolved >= self::LONG_BREAK_DAYS * 86400;
    }

    /**
     * @param list<float> $values
     */
    private static function shrunkMean(array $values): float
    {
        return array_sum($values) / (count($values) + self::KAPPA);
    }
}
