<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Results\InsightsSoloResult;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\InsightsTimeOfDay;
use SpeedPuzzling\Web\Value\ShrunkEffect;

/**
 * Derives what every section needs from the player's solo results, once, over all of them (filters come after: "your
 * usual" at a moment is your usual, whatever the page filters). Definitions with their reasons:
 * docs/features/insights/computation.md "Core sections" §5 - the same ratio and form as the profile card; the residual
 * of a repeat also takes your own repeat gain out (ownRepeatGains()), which the profile card does not.
 */
readonly final class InsightsRowsPreparer
{
    public const int FORM_HALF_WINDOW = 75 * InsightsMath::DAY;

    /**
     * @param list<InsightsSoloResult> $results oldest first (GetInsightsSoloResults' order)
     * @param null|DateTimeZone $timezone the player's own zone; without one the logging day is UTC's and there is no time of day
     * @return list<InsightsRow> in the same order
     */
    public function prepare(array $results, LearningFactors $learningFactors, null|DateTimeZone $timezone): array
    {
        $utc = new DateTimeZone('UTC');
        $ratios = [];
        $moments = [];
        $points = [];

        foreach ($results as $i => $result) {
            $ratios[$i] = $result->ratio();
            $moments[] = $result->solvedAt->getTimestamp();

            // Your usual: boxed first tries only - unboxed is another discipline (the profile card's rule)
            if ($result->firstAttempt && $result->unboxed === false && $ratios[$i] !== null) {
                $points[] = [$moments[$i], $ratios[$i]];
            }
        }

        $forms = InsightsMath::rollingMedian($points, $moments, self::FORM_HALF_WINDOW);

        $communityResiduals = [];

        foreach ($results as $i => $result) {
            $ratio = $ratios[$i];
            $form = $forms[$i];
            $communityResiduals[$i] = $ratio !== null && $form !== null && $form > 0
                ? $ratio / $form / $learningFactors->factor($result->piecesCount, $result->attempt)
                : null;
        }

        $repeatGains = self::ownRepeatGains($results, $communityResiduals);

        $rows = [];
        $latestDate = null;
        $perDate = [];

        foreach ($results as $i => $result) {
            $ratio = $ratios[$i];
            $form = $forms[$i];
            $residual = $communityResiduals[$i];

            if ($residual !== null && $result->attempt >= 2) {
                $residual /= $repeatGains[min($result->attempt, LearningFactors::MAX_ATTEMPT)] ?? 1.0;
            }

            $logged = $result->trackedAt->setTimezone($timezone ?? $utc);
            $day = $result->finishedAt ?? $logged;
            $solveDate = $day->format('Y-m-d');

            $timeOfDay = null;

            // "When you logged": only with your zone, and only where the logging day is the solve day - and never for a
            // result from a spreadsheet import, which was "logged" at a made-up noon
            if ($timezone !== null && $result->fromSpreadsheetImport === false && ($result->finishedAt === null || $result->finishedAt->format('Y-m-d') === $logged->format('Y-m-d'))) {
                $timeOfDay = InsightsTimeOfDay::ofHour((int) $logged->format('G'));
            }

            // A result known to its month or year only stands on the first day of that period: it has no weekday, is
            // no "n-th solve of the day" and no day to count a break from (docs/features/data-import/date-precision.md)
            $hasDay = $result->finishedAt === null || $result->datePrecision === DatePrecision::Day;

            $daysSincePrevious = $latestDate === null || $hasDay === false ? null : max(0, self::daysBetween($latestDate, $solveDate));

            if ($hasDay && ($latestDate === null || $solveDate > $latestDate)) {
                $latestDate = $solveDate;
            }

            $sameDayIndex = $hasDay ? $perDate[$solveDate] ?? 0 : 0;

            if ($hasDay) {
                $perDate[$solveDate] = $sameDayIndex + 1;
            }

            $rows[] = new InsightsRow(
                result: $result,
                ratio: $ratio,
                form: $form,
                residual: $residual,
                solveDate: $solveDate,
                solveMoment: $moments[$i],
                weekday: $hasDay ? (int) $day->format('N') : InsightsRow::NO_WEEKDAY,
                timeOfDay: $timeOfDay,
                daysSincePrevious: $daysSincePrevious,
                sameDayIndex: $sameDayIndex,
            );
        }

        return $rows;
    }

    /**
     * How your repeats sit against the community's learning factor, per attempt (2, 3, 4 and later as 4): the shrunk
     * median of your boxed repeats' residuals (ShrunkEffect, n / (n + 8), nothing below its 5 results) - 1.12 = your
     * repeats run 12 % slower than "your usual × what everybody gains on a repeat". A repeat's residual is divided by
     * it, so every split compares a repeat with your own usual on repeats. Without it, a player who gains less (or
     * more) from repeating than the community leaked that one difference into every row - weekdays, breaks, difficulty
     * tiers - as if they were slower (or faster) everywhere (2026-12-12). How much you gain from a repeat is the
     * learning curve's question (LearningCurveBuilder), so the skill map has no "Repeats" row.
     *
     * @param list<InsightsSoloResult> $results
     * @param array<int, null|float> $communityResiduals ratio ÷ form ÷ the community's learning factor, by result index
     * @return array<int, float> attempt (2-4) => factor
     */
    private static function ownRepeatGains(array $results, array $communityResiduals): array
    {
        /** @var array<int, list<float>> $byAttempt */
        $byAttempt = [];

        foreach ($results as $i => $result) {
            $residual = $communityResiduals[$i] ?? null;

            if ($residual !== null && $result->attempt >= 2 && $result->unboxed === false) {
                $byAttempt[min($result->attempt, LearningFactors::MAX_ATTEMPT)][] = $residual;
            }
        }

        $gains = [];

        foreach ($byAttempt as $attempt => $residuals) {
            $effect = ShrunkEffect::of($residuals);

            if ($effect !== null) {
                $gains[$attempt] = 1.0 + $effect->effect;
            }
        }

        return $gains;
    }

    private static function daysBetween(string $from, string $to): int
    {
        $fromDate = new DateTimeImmutable($from . ' 00:00:00', new DateTimeZone('UTC'));
        $toDate = new DateTimeImmutable($to . ' 00:00:00', new DateTimeZone('UTC'));

        return (int) round(($toDate->getTimestamp() - $fromDate->getTimestamp()) / InsightsMath::DAY);
    }
}
