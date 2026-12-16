<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\RecapGroupPredicted;
use SpeedPuzzling\Web\Results\RecapGroupPredictionCard;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\PredictionZones;
use SpeedPuzzling\Web\Value\RecapTextSet;
use SpeedPuzzling\Web\Value\RoughEstimateNote;

/**
 * The recap's pair/team card (D6: the frozen prediction + "Your next try together", docs/features/pair-team-predictions/
 * README.md) - like RecapPredictionCardBuilder, whose zones, bar and tone it shares (docs/features/insights/
 * prediction-feel.md), with the texts that fit two and more people.
 *
 * Rough (D5 + the gate verdict after step 1 - LineUpEstimate::$rough already carries the gate): no zones and no bar, only
 * the wider range, the one the puzzle page and the next try show. The time is read against that range: inside it nothing
 * is graded, and a guess that was too short is our mistake, never theirs.
 */
readonly final class RecapGroupPredictionCardBuilder
{
    public function __construct(
        private PredictionWindowFormatter $windowFormatter,
        private PuzzlingTimeFormatter $timeFormatter,
        private PredictionZoneBarFactory $zoneBarFactory,
        private RecapTextPicker $textPicker,
    ) {
    }

    /**
     * @param null|LineUpEstimate $predicted the frozen prediction (GetGroupShownPrediction) - null: none was made
     * @param null|LineUpEstimate $nextTry the line-up's estimate now (only for a member of it - $full)
     * @param list<string> $guestNames the guests of the result's own line-up - the one the frozen row was made for (its
     *                                 fingerprint drops the row when the line-up changes); they only say WHY a stored
     *                                 rough prediction was rough, never whether it was
     */
    public function build(null|LineUpEstimate $predicted, null|int $timeSeconds, int $size, null|LineUpEstimate $nextTry, bool $full, array $guestNames = []): null|RecapGroupPredictionCard
    {
        $predictedPart = $predicted !== null && $timeSeconds !== null && $timeSeconds > 0 && $predicted->predictedSeconds > 0
            ? $this->predicted($predicted, $timeSeconds, $size <= 2, $full)
            : null;
        $nextTry = $full && $nextTry !== null && $nextTry->predictedSeconds > 0 ? $nextTry : null;

        if ($predictedPart === null && $nextTry === null) {
            return null;
        }

        [$basisKey, $basisParams] = $predicted !== null ? self::basis($predicted) : ['', []];

        $roughNote = $predicted !== null && $predictedPart !== null && $predictedPart->rough
            ? RoughEstimateNote::of($guestNames, $predicted, 'recap_prediction.group.rough_why', $full ? 'recap_prediction.group.rough_guest' : 'recap_prediction.group.rough_guest_other')
            : null;

        // Never the same thing twice: "Puzzle number 212 together!" is the count, and a rough one says why by itself
        $saidAlready = match ($predicted?->basis) {
            LineUpEstimateBasis::Together => $predictedPart?->nthTogether !== null,
            LineUpEstimateBasis::Members => in_array($roughNote?->reason, ['together', 'guest'], true),
            default => false,
        };

        if ($saidAlready) {
            $basisKey = '';
        }

        return new RecapGroupPredictionCard(
            pair: $size <= 2,
            predicted: $predictedPart,
            basisKey: $full && $predictedPart !== null ? $basisKey : '',
            basisParams: $full ? $basisParams : [],
            nextTry: $nextTry,
            nextTryRangeText: $nextTry !== null ? $this->windowFormatter->compact($nextTry->rough ? $nextTry->range80() : $nextTry->window()) : null,
            full: $full,
            roughNote: $roughNote,
        );
    }

    private function predicted(LineUpEstimate $predicted, int $timeSeconds, bool $pair, bool $full): RecapGroupPredicted
    {
        $zones = null;
        $zone = null;

        if ($predicted->rough) {
            $range = $predicted->range80();
            $rangeText = $this->windowFormatter->compact($range);
            $textSet = match (true) {
                $timeSeconds < $range->lowSeconds => RecapTextSet::Great,
                $timeSeconds <= $range->highSeconds => RecapTextSet::Within,
                default => RecapTextSet::RoughGuess,
            };
        } else {
            $zones = PredictionZones::of($predicted->window(), $predicted->range80());
            $zone = $zones->zoneOf($timeSeconds);
            $textSet = RecapTextSet::ofZone($zone);
            $rangeText = PredictionWindowFormatter::unbroken($this->windowFormatter->range($zones->window, PredictionWindowFormatter::inMinutes($zones)));
        }

        $texts = $full ? $this->textPicker->forGroup($textSet, $pair) : null;

        return new RecapGroupPredicted(
            zone: $zone,
            textSet: $full ? $textSet : null,
            headlineKey: $texts['headline'] ?? null,
            messageKey: $texts['message'] ?? null,
            rough: $predicted->rough,
            timeText: $this->timeFormatter->shortTime($timeSeconds),
            rangeText: $rangeText,
            bar: $zones !== null ? $this->zoneBarFactory->create($zones, $timeSeconds) : null,
            // This one included - the line-up's printed "N together" as it was stored at the add
            nthTogether: $full && $predicted->resultsTogether > 0 ? $predicted->resultsTogether + 1 : null,
        );
    }

    /**
     * What it rested on, from what the line-up shares only (D6) - never a fact about one member
     *
     * @return array{0: string, 1: array<string, int|string>}
     */
    public static function basis(LineUpEstimate $estimate): array
    {
        $prefix = 'recap_prediction.group.basis.';

        return match ($estimate->basis) {
            LineUpEstimateBasis::OwnTime => [$prefix . 'own_time', []],
            LineUpEstimateBasis::Together => [$prefix . 'together', ['%count%' => max(1, $estimate->resultsTogether)]],
            LineUpEstimateBasis::Members => [$prefix . 'members', []],
        };
    }
}
