<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * The break between two solves of the same puzzle, once it is long enough to be worth a word on the prediction card
 * (docs/features/insights/prediction-feel.md, decision 11): whole calendar months up to 12, then "more than N years".
 * Whether the prediction counted it in depends on the model: ShownPredictionModel::BREAK_COUNTING_VERSIONS.
 */
readonly final class SolveBreak
{
    /** Under two months a repeat is an ordinary one */
    public const int FROM_MONTHS = 2;

    private function __construct(
        public int $months,
    ) {
    }

    public static function between(null|DateTimeImmutable $last, null|DateTimeImmutable $solvedAt): null|self
    {
        if ($last === null || $solvedAt === null || $last >= $solvedAt) {
            return null;
        }

        $difference = $last->diff($solvedAt);
        $months = $difference->y * 12 + $difference->m;

        return $months >= self::FROM_MONTHS ? new self($months) : null;
    }

    public function translationKey(): string
    {
        return 'recap_prediction.break.' . ($this->months <= 12 ? 'months' : 'years');
    }

    /**
     * Months up to 12, then the whole years it is more than (13 months = "more than a year", 24 = "more than a year" too,
     * 25 = "more than 2 years") - chosen by %count%
     */
    public function count(): int
    {
        return $this->months <= 12 ? $this->months : intdiv($this->months - 1, 12);
    }
}
