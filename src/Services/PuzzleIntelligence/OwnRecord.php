<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Value\OwnRecordInputs;
use SpeedPuzzling\Web\Value\OwnResult;
use SpeedPuzzling\Web\Value\PiecesGroup;

/**
 * The player's own record and their breaks from puzzling altogether before one solve (README "Candidate v12") - one
 * definition for the daily fit, the live readers and the reconstruction. Pure: the callers bring the rows.
 *
 * A result row = one earlier solve with its STORED base prediction: v7's row of a first try, v11's of a repeat (the kinds
 * never mix). Its miss = ln(seconds ÷ predicted); its size = |miss| ÷ the stated width ln(high80 ÷ low80) ÷ RANGE_SIGMAS,
 * clipped at SIZE_CLIP. A time without such a row (missing, pending, "not predictable") is left out (OwnResult::of()) - it is no miss of 0.
 *
 * Known then (one rule for the misses and the breaks): a result counts when it lies strictly before this one in
 * (solved, tracked) AND was recorded no later than this one - a result added afterwards for an earlier day was not known
 * when this one was predicted, so a prediction reconstructed later reads the same rows as the live one did.
 *
 * A break is a time without any sign of the player: neither solved nor RECORDED anything. Old solves logged later (a new
 * member's first days, a spreadsheet, a forgotten one) lie far apart on the calendar without a break between them.
 */
final class OwnRecord
{
    /** The last known results of the kind that are read, and how many of them the signed miss and the size record use */
    public const int RESULTS = 200;
    public const int OWN_RESULTS = 61;
    public const int SIZE_RESULTS = 80;
    /** The last known results of any kind (solo, pair, team; timed or not) the breaks are read from */
    public const int ACTIVITY = 40;

    public const float OWN_HALF_LIFE = 10.0;
    public const float OWN_KAPPA = 5.0;
    public const float OWN_CLIP = 0.4;
    public const float RECORD_HALF_LIFE = 50.0;
    public const float RECORD_KAPPA = 20.0;
    public const float SIZE_HALF_LIFE = 20.0;
    public const float SIZE_KAPPA = 10.0;
    public const float SIZE_CLIP = 4.0;
    public const float RANGE_SIGMAS = 2.563;
    /** The mean size of a miss (0.80 - 0.82 in every fit window measured): 1 = as far off as the ranges say */
    public const float ORDINARY_SIZE = 0.8;

    public const int ORDINARY_DAYS = 7;
    /** A break from puzzling worth fading out afterwards - and a word on the card */
    public const int BREAK_DAYS = 30;
    public const float RETURN_HALF_LIFE = 3.0;

    /**
     * @param list<OwnResult> $results the known results of the kind, newest first - the last RESULTS are enough (known())
     * @param list<array{0: int, 1: int}> $days the calendar days (days since the epoch) the known results of any kind were solved
     *                                          and recorded on, newest solved first - the last ACTIVITY are enough, the ones
     *                                          of $day included (knownDays())
     */
    public static function inputs(array $results, PiecesGroup $group, array $days, int $day): OwnRecordInputs
    {
        [$ownSum, $recordSum, $recordWeight, $sizeSum, $sizeWeight] = [0.0, 0.0, 0.0, 0.0, 0.0];
        $ownWeight = 0.0;
        [$w, $wRecord, $wSize] = [1.0, 1.0, 1.0];
        [$fOwn, $fRecord, $fSize] = [0.5 ** (1 / self::OWN_HALF_LIFE), 0.5 ** (1 / self::RECORD_HALF_LIFE), 0.5 ** (1 / self::SIZE_HALF_LIFE)];
        [$used, $usedSize] = [0, 0];

        foreach ($results as $result) {
            if ($used >= self::RESULTS) {
                break;
            }

            if ($used++ < self::OWN_RESULTS) {
                $ownSum += $w * max(-self::OWN_CLIP, min(self::OWN_CLIP, $result->miss));
                $ownWeight += $w;
                $w *= $fOwn;
            }

            $recordSum += $wRecord * $result->size / self::ORDINARY_SIZE;
            $recordWeight += $wRecord;
            $wRecord *= $fRecord;

            if ($result->group === $group && $usedSize++ < self::SIZE_RESULTS) {
                $sizeSum += $wSize * $result->size / self::ORDINARY_SIZE;
                $sizeWeight += $wSize;
                $wSize *= $fSize;
            }
        }

        [$awayDays, $returning] = self::breaks($days, $day);

        return new OwnRecordInputs(
            $ownSum / ($ownWeight + self::OWN_KAPPA),
            log(($recordSum + self::RECORD_KAPPA) / ($recordWeight + self::RECORD_KAPPA)),
            log(($sizeSum + self::SIZE_KAPPA) / ($sizeWeight + self::SIZE_KAPPA)),
            self::far($awayDays),
            $returning,
            $awayDays,
        );
    }

    public static function miss(int $seconds, int $predictedSeconds): float
    {
        return log($seconds / $predictedSeconds);
    }

    /**
     * |miss| against the stated 80 % range (a standard deviation of it) - the range has a width (OwnResult::of())
     */
    public static function size(float $miss, int $low80, int $high80): float
    {
        return min(abs($miss) / (log($high80 / $low80) / self::RANGE_SIGMAS), self::SIZE_CLIP);
    }

    /**
     * The last RESULTS results known before a solve, newest first.
     *
     * @param list<OwnResult> $results in the (solved, tracked) order, oldest first
     * @return list<OwnResult>
     */
    public static function known(array $results, float $solved, float $tracked): array
    {
        $known = [];

        for ($i = self::countBefore($results, $solved, $tracked) - 1; $i >= 0 && count($known) < self::RESULTS; $i--) {
            if ($results[$i]->tracked <= $tracked) {
                $known[] = $results[$i];
            }
        }

        return $known;
    }

    /**
     * The days (solved, recorded) of the last ACTIVITY results of any kind known before a solve, newest first.
     *
     * @param list<float> $activity solved, tracked, solved, tracked … in that order, oldest first
     * @return list<array{0: int, 1: int}>
     */
    public static function knownDays(array $activity, float $solved, float $tracked): array
    {
        [$low, $high] = [0, intdiv(count($activity), 2)];

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ([$activity[2 * $middle], $activity[2 * $middle + 1]] < [$solved, $tracked]) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        $days = [];

        for ($i = $low - 1; $i >= 0 && count($days) < self::ACTIVITY; $i--) {
            if ($activity[2 * $i + 1] <= $tracked) {
                $days[] = [self::dayOf($activity[2 * $i]), self::dayOf($activity[2 * $i + 1])];
            }
        }

        return $days;
    }

    /**
     * @param list<OwnResult> $results
     */
    private static function countBefore(array $results, float $solved, float $tracked): int
    {
        [$low, $high] = [0, count($results)];

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ([$results[$middle]->solved, $results[$middle]->tracked] < [$solved, $tracked]) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    public static function far(null|int $days): float
    {
        return log(1.0 + max(0, ($days ?? 0) - self::ORDINARY_DAYS) / 30.0);
    }

    /**
     * The calendar day of a moment in seconds (the columns' wall time read as UTC)
     */
    public static function dayOf(float $moment): int
    {
        return (int) floor($moment / 86400);
    }

    /**
     * Days since the last sign of the player before this day, and the last finished break of BREAK_DAYS or more: far() of its
     * length, halved by every RETURN_HALF_LIFE results since it ended. The solve that ends a break has it in the first
     * number alone.
     *
     * @param list<array{0: int, 1: int}> $days solved, recorded - newest solved first
     * @return array{0: null|int, 1: float}
     */
    private static function breaks(array $days, int $day): array
    {
        $days = array_slice($days, 0, self::ACTIVITY);
        // The last day anything of this result or an older one was solved or recorded on
        $signs = [];
        $latest = PHP_INT_MIN;

        for ($i = count($days) - 1; $i >= 0; $i--) {
            $signs[$i] = $latest = max($latest, ...$days[$i]);
        }

        $away = null;
        $later = $day;

        foreach ($days as $index => [$solved]) {
            if ($away === null && $solved < $day) {
                $away = max(0, $day - $signs[$index]);
            }

            if ($later - $signs[$index] >= self::BREAK_DAYS) {
                // $index = the results since the break before this one (0 = this one ended it)
                return [$away, $index > 0 ? self::far($later - $signs[$index]) * 0.5 ** ($index / self::RETURN_HALF_LIFE) : 0.0];
            }

            $later = $solved;
        }

        return [$away, 0.0];
    }
}
