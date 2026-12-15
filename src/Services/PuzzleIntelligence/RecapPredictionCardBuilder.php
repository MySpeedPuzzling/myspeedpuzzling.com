<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\RecapGoodNewsFacts;
use SpeedPuzzling\Web\Results\RecapPredictionCard;
use SpeedPuzzling\Web\Results\RecapPredictionFact;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Twig\PredictionWindowTwigExtension;
use SpeedPuzzling\Web\Value\DifficultySource;
use SpeedPuzzling\Web\Value\OwnBestOutlook;
use SpeedPuzzling\Web\Value\PaceSource;
use SpeedPuzzling\Web\Value\PredictionBasis;
use SpeedPuzzling\Web\Value\PredictionZone;
use SpeedPuzzling\Web\Value\PredictionZones;
use SpeedPuzzling\Web\Value\PuzzlingBreak;
use SpeedPuzzling\Web\Value\RecapTextSet;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolveBreak;

/**
 * The recap's prediction card from what was stored for the solve (docs/features/insights/prediction-feel.md): the zone of
 * the time (PredictionZones - the shown, rounded ranges, so the words, the dot and the minutes on the bar always agree),
 * a headline and a short message drawn by chance from the zone's set, our prediction and the time in plain words, one
 * true good fact. Never failure wording. A solve added days after it was solved gets no verdict: the card says what we
 * would have predicted then.
 *
 * Only what the stored data supports is said: the basis line from the shown model's side row (PredictionBasis), the
 * facts from the stored last time / attempt / ranges; anything missing is left out, never guessed. No odds anywhere on
 * the card (Jan 2026-12-14) - the hit rates live on the methodology page.
 */
readonly final class RecapPredictionCardBuilder
{
    /** A difficulty within this many percent of 1.0 reads as "average" */
    public const int AVERAGE_WITHIN_PERCENT = 3;

    public function __construct(
        private PredictionWindowFormatter $windowFormatter,
        private PuzzlingTimeFormatter $timeFormatter,
        private PredictionZoneBarFactory $zoneBarFactory,
        private RecapTextPicker $textPicker,
        private RecapGoodNewsPicker $goodNewsPicker,
    ) {
    }

    public function build(
        TimePredictionResult $prediction,
        int $timeSeconds,
        int $piecesCount,
        bool $backDated,
        PredictionBasis $basis,
        null|RecapGoodNewsFacts $goodNewsFacts = null,
        null|DateTimeImmutable $lastSolveDate = null,
        null|TimePredictionResult $nextTry = null,
        bool $full = true,
        null|DateTimeImmutable $solvedAt = null,
        null|int $awayDays = null,
    ): RecapPredictionCard {
        $window = PredictionWindowTwigExtension::windowOf($prediction);
        $zones = PredictionZones::of($window, PredictionWindowTwigExtension::range80Of($prediction));
        $zone = $zones->zoneOf($timeSeconds);
        $firstTry = !$prediction->isPersonalized;
        [$basisKey, $basisParams] = self::basis($prediction, $basis, $piecesCount);
        $break = $full && $prediction->isPersonalized ? SolveBreak::between($lastSolveDate, $solvedAt) : null;

        $textSet = match (true) {
            !$full => null,
            $backDated => RecapTextSet::BackDated,
            // A time waiting for verification: calmer texts than Wow's (no speed camera)
            $zone === PredictionZone::Wow && $goodNewsFacts !== null && $goodNewsFacts->suspicious => RecapTextSet::Great,
            !$zone->isOnPaceOrFaster() && RecapGoodNewsPicker::isPersonalBest($goodNewsFacts, $timeSeconds) => RecapTextSet::PersonalBest,
            // The calm zones after a long break: glad to see the player back, whatever the time
            !$zone->isOnPaceOrFaster() && $break !== null => RecapTextSet::AfterBreak,
            default => RecapTextSet::ofZone($zone),
        };
        $texts = $textSet !== null ? $this->textPicker->forPlayer($textSet) : null;

        return new RecapPredictionCard(
            zone: $zone,
            backDated: $backDated,
            textSet: $textSet,
            headlineKey: $texts['headline'] ?? null,
            messageKey: $texts['message'] ?? null,
            // A first try for the prediction, yet the player has an unboxed time here: "first try" would be wrong
            firstTry: $firstTry && $goodNewsFacts?->previousBest === null,
            attempt: $prediction->isPersonalized ? $prediction->predictedAttemptNumber : null,
            timeText: $this->timeFormatter->shortTime($timeSeconds),
            rangeText: PredictionWindowFormatter::unbroken($this->windowFormatter->range($window, PredictionWindowFormatter::inMinutes($zones))),
            slowerLimitText: $zone === PredictionZone::Within && $zones->withinUntil !== null ? $this->windowFormatter->limit($zones->withinUntil, $zones) : null,
            bar: $this->zoneBarFactory->create($zones, $timeSeconds),
            goodNews: $full && !$backDated && $goodNewsFacts !== null
                ? $this->goodNewsPicker->pick($goodNewsFacts, $zone, $timeSeconds, $piecesCount, $firstTry && ($basis->difficultySource ?? $prediction->difficultySource) !== DifficultySource::Image ? self::difficulty($prediction, $basis) : null)
                : null,
            basisKey: $basisKey,
            basisParams: $basisParams,
            // Said only for the versions that count the break explicitly (v8 on); v3 and v7 move repeats by coarse gap
            // buckets at most. The texts above welcome the player back whatever the version: that is true either way.
            break: in_array($basis->modelVersion, ShownPredictionModel::BREAK_COUNTING_VERSIONS, true) ? $break : null,
            away: $full && in_array($basis->modelVersion, ShownPredictionModel::AWAY_COUNTING_VERSIONS, true) ? PuzzlingBreak::ofDays($awayDays) : null,
            // The candidate model (v7) moves a first try by the player's taste for puzzles like this one
            // (CandidatePredictionCalculator::taste()); a repeat has no taste
            tuned: $full && $firstTry && in_array($basis->modelVersion, ShownPredictionModel::TASTE_VERSIONS, true),
            facts: $full ? $this->facts($prediction, $basis, $piecesCount, $zones, $lastSolveDate) : [],
            nextTry: $full ? $nextTry : null,
            nextTryRangeText: $full && $nextTry !== null ? PredictionWindowFormatter::unbroken($this->windowFormatter->range(PredictionWindowTwigExtension::windowOf($nextTry))) : null,
            nextTryText: $full && $nextTry !== null ? $this->windowFormatter->margin($nextTry->predictedSeconds) : null,
            nextTryBestText: $full && $nextTry !== null ? $this->bestHardToBeat($nextTry, $timeSeconds, $goodNewsFacts) : null,
            full: $full,
        );
    }

    /**
     * The player's best time on the puzzle, this solve included, where the next try is expected no faster than it. Only
     * while this solve is still their last one there: a recap opened later knows nothing of the times in between.
     */
    private function bestHardToBeat(TimePredictionResult $nextTry, int $timeSeconds, null|RecapGoodNewsFacts $facts): null|string
    {
        if ($facts === null || $facts->suspicious || $nextTry->lastTimeSeconds !== $timeSeconds) {
            return null;
        }

        $best = min($timeSeconds, $facts->previousBest ?? $timeSeconds);
        // As shown: whole minutes
        $shown = (int) round($nextTry->predictedSeconds / 60) * 60;

        return OwnBestOutlook::of($nextTry->predictedSeconds, $shown, $best) === OwnBestOutlook::BarHigh ? $this->timeFormatter->shortTime($best) : null;
    }

    /**
     * The basis line: what the prediction rested on, as a translation key with its parameters
     *
     * @return array{0: string, 1: array<string, int|string>}
     */
    public static function basis(TimePredictionResult $prediction, PredictionBasis $basis, int $piecesCount): array
    {
        $prefix = 'recap_prediction.basis.';

        if ($prediction->isPersonalized) {
            return [$prefix . 'personal', ['%count%' => max(1, $prediction->personalSolveCount ?? 1)]];
        }

        // A pending prediction is computed now and carries its own basis; a stored one has it on its side row
        $source = $basis->difficultySource ?? $prediction->difficultySource;
        $k = $basis->kIndices ?? $prediction->kIndices;
        $pace = $basis->paceSource ?? $prediction->paceSource;
        $otherSizes = $pace !== null && !in_array($pace, [PaceSource::Own, PaceSource::PooledOwn], true);
        $suffix = $otherSizes ? '_other_sizes' : '';

        return match (true) {
            $source === DifficultySource::Solves && $k !== null && $k > 0 => [$prefix . 'solves' . $suffix, ['%pieces%' => $piecesCount, '%count%' => $k]],
            $source === DifficultySource::Shrunk => [$prefix . 'shrunk' . $suffix, []],
            $source === DifficultySource::Image => [$prefix . 'image' . $suffix, []],
            default => [$prefix . 'general', []],
        };
    }

    /**
     * The facts of "Why?", each a label and its value: the last time and the speed-up we expected, or how hard the puzzle
     * is, then the two ranges the bar draws
     *
     * @return list<RecapPredictionFact>
     */
    private function facts(TimePredictionResult $prediction, PredictionBasis $basis, int $piecesCount, PredictionZones $zones, null|DateTimeImmutable $lastSolveDate): array
    {
        $prefix = 'recap_prediction.fact.';
        $facts = [];

        if ($prediction->isPersonalized && $prediction->lastTimeSeconds !== null && $prediction->lastTimeSeconds > 0) {
            // Attempt #2: the last time is the first one
            $label = $prediction->predictedAttemptNumber === 2 ? 'first_time' : 'last_time';
            $facts[] = new RecapPredictionFact(
                value: $this->timeFormatter->shortTime($prediction->lastTimeSeconds),
                labelKey: $prefix . $label . ($lastSolveDate !== null ? '_on' : ''),
                date: $lastSolveDate,
            );

            $gain = (int) round(($prediction->lastTimeSeconds - $prediction->predictedSeconds) / $prediction->lastTimeSeconds * 100);

            if ($gain >= 1) {
                $facts[] = new RecapPredictionFact(
                    value: $prefix . 'expected_gain_value',
                    labelKey: $prefix . 'expected_gain',
                    params: ['%percent%' => $gain],
                    valueIsKey: true,
                );
            }
        }

        if (!$prediction->isPersonalized) {
            $difficulty = self::difficulty($prediction, $basis);
            $source = $basis->difficultySource ?? $prediction->difficultySource;
            $k = $basis->kIndices ?? $prediction->kIndices;

            if ($difficulty !== null && $source !== null) {
                $percent = (int) round(($difficulty - 1.0) * 100);
                [$subKey, $subParams] = match (true) {
                    $source === DifficultySource::Solves && $k !== null && $k > 0 => [$prefix . 'from_players', ['%count%' => $k]],
                    $source === DifficultySource::Image => [$prefix . 'from_picture', []],
                    default => [$prefix . 'from_few', []],
                };

                $facts[] = new RecapPredictionFact(
                    value: $prefix . match (true) {
                        abs($percent) < self::AVERAGE_WITHIN_PERCENT => 'average_value',
                        $percent > 0 => 'harder_value',
                        default => 'easier_value',
                    },
                    labelKey: $prefix . 'difficulty',
                    params: ['%pieces%' => $piecesCount, '%percent%' => abs($percent)],
                    valueIsKey: true,
                    subKey: $subKey,
                    subParams: $subParams,
                );
            }
        }

        $range80 = $zones->outerRange();
        $inMinutes = PredictionWindowFormatter::inMinutes($zones);
        $pace = $this->windowFormatter->range($zones->window, $inMinutes);
        $whole = $range80 !== null ? $this->windowFormatter->range($range80, $inMinutes) : null;
        $facts[] = new RecapPredictionFact(value: $pace, labelKey: $prefix . 'pace_range');

        // Both ends can meet the likely window's: the second range would only repeat the first
        if ($whole !== null && $whole !== $pace) {
            $facts[] = new RecapPredictionFact(value: $whole, labelKey: $prefix . 'whole_range');
        }

        return $facts;
    }

    private static function difficulty(TimePredictionResult $prediction, PredictionBasis $basis): null|float
    {
        return $basis->difficulty ?? ($prediction->difficultyForPlayer > 0.0 ? $prediction->difficultyForPlayer : null);
    }
}
