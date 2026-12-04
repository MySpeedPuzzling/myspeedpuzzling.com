<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Scoring;

use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\OfficialResultsRanking;
use SpeedPuzzling\Web\Value\StandingScoreStatus;

/**
 * What the field modes read of a field (the week cells a cell is compared with - LeagueCalculator step 2): a place by
 * the official ranking (finished by time, unfinished by pieces placed - no limit needed, plan §3.2.7), the best and
 * the median finished score.
 */
final readonly class LeagueField
{
    /**
     * 1 + the cells of the field strictly better than this one (equal results share the place: 1, 2, 2, 4).
     *
     * @param list<StandingRoundScore> $field
     */
    public static function place(StandingRoundScore $cell, array $field): int
    {
        if ($cell->result === null) {
            return count($field) + 1;
        }

        $better = 0;

        foreach ($field as $other) {
            if ($other->result !== null && OfficialResultsRanking::compare($other->result, $cell->result) < 0) {
                $better++;
            }
        }

        return $better + 1;
    }

    /**
     * @param list<StandingRoundScore> $field
     */
    public static function bestFinished(array $field): null|int
    {
        $finished = self::finishedSeconds($field);

        return $finished === [] ? null : min($finished);
    }

    /**
     * The median finished score (the mean of the two middle ones for an even count), rounded.
     *
     * @param list<StandingRoundScore> $field
     */
    public static function medianFinished(array $field): null|int
    {
        $finished = self::finishedSeconds($field);

        if ($finished === []) {
            return null;
        }

        sort($finished);
        $middle = intdiv(count($finished), 2);

        return count($finished) % 2 === 1
            ? $finished[$middle]
            : (int) round(($finished[$middle - 1] + $finished[$middle]) / 2);
    }

    /**
     * 10000 × reference ÷ the cell's score (basis points) for a finished cell; 0 for any other.
     */
    public static function percentOf(StandingRoundScore $cell, null|int $reference): int
    {
        if ($cell->status !== StandingScoreStatus::Finished || $cell->scoreSeconds === null || $cell->scoreSeconds <= 0 || $reference === null) {
            return 0;
        }

        return (int) round(10000 * $reference / $cell->scoreSeconds);
    }

    /**
     * @param list<StandingRoundScore> $field
     *
     * @return list<int>
     */
    private static function finishedSeconds(array $field): array
    {
        $seconds = [];

        foreach ($field as $score) {
            if ($score->status === StandingScoreStatus::Finished && $score->scoreSeconds !== null) {
                $seconds[] = $score->scoreSeconds;
            }
        }

        return $seconds;
    }
}
