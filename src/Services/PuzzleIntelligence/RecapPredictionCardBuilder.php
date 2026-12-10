<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\RecapPredictionCard;
use SpeedPuzzling\Web\Results\RecapPredictionFact;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Twig\PredictionWindowTwigExtension;
use SpeedPuzzling\Web\Value\DifficultySource;
use SpeedPuzzling\Web\Value\PaceSource;
use SpeedPuzzling\Web\Value\PredictionBasis;
use SpeedPuzzling\Web\Value\PredictionWindow;
use SpeedPuzzling\Web\Value\RecapPredictionOutcome;
use SpeedPuzzling\Web\Value\ShownPredictionModel;

/**
 * The recap's prediction card from what was stored for the solve (docs/features/insights/README.md §3 "Prediction
 * windows"). The outcome is read against the window as shown (PredictionWindow: the calibrated 50 % "likely" window,
 * rounded), so the headline, the dot's colour and the end labels always agree with the numbers on the card. Never
 * failure wording: inside = "Right on your pace", faster = the margin ahead, slower = "Just past your window" in calm
 * slate. A solve added days after it was solved gets no verdict - the window is what we would have predicted then.
 *
 * Only what the stored data supports is said: the basis line from the shown model's side row (PredictionBasis), the
 * facts from the stored last time / attempt / window; anything missing is left out, never guessed.
 */
readonly final class RecapPredictionCardBuilder
{
    /** Inside the bar: the dot never sits on the very edge */
    public const float DOT_MIN = 3.0;
    public const float DOT_MAX = 97.0;

    /** The bar's scale = the windows ± this share of their width */
    public const float SCALE_PADDING = 0.2;

    /** Without an 80 % range (models before v3) the 50 % window takes this share of the bar */
    public const float PADDING_WITHOUT_RANGE80 = 0.6;

    /** A difficulty within this many percent of 1.0 reads as "average" */
    public const int AVERAGE_WITHIN_PERCENT = 3;

    public function __construct(
        private PredictionWindowFormatter $windowFormatter,
        private PuzzlingTimeFormatter $timeFormatter,
    ) {
    }

    public function build(
        TimePredictionResult $prediction,
        int $timeSeconds,
        int $piecesCount,
        bool $backDated,
        PredictionBasis $basis,
        null|DateTimeImmutable $lastSolveDate = null,
        null|TimePredictionResult $nextTry = null,
        bool $full = true,
    ): RecapPredictionCard {
        $window = PredictionWindowTwigExtension::windowOf($prediction);
        $range80 = PredictionWindowTwigExtension::range80Of($prediction);
        $margin = $window->marginOf($timeSeconds);
        $firstTry = !$prediction->isPersonalized;

        $outcome = match (true) {
            $backDated => RecapPredictionOutcome::BackThen,
            $margin < 0 => RecapPredictionOutcome::Ahead,
            $margin > 0 => RecapPredictionOutcome::Past,
            default => RecapPredictionOutcome::Inside,
        };

        [$lowLabel, $highLabel] = $this->windowFormatter->ends($window);
        [$band50Left, $band50Width, $band80Left, $band80Width, $dot] = self::bar($window, $range80, $timeSeconds);
        [$basisKey, $basisParams] = self::basis($prediction, $basis, $piecesCount);

        return new RecapPredictionCard(
            outcome: $outcome,
            firstTry: $firstTry,
            attempt: $prediction->isPersonalized ? $prediction->predictedAttemptNumber : null,
            marginText: $this->windowFormatter->margin($margin),
            farPast: $margin > $window->highSeconds - $window->lowSeconds,
            timeText: $this->timeFormatter->shortTime($timeSeconds),
            window: $window,
            rangeText: $this->windowFormatter->range($window),
            lowLabel: $lowLabel,
            highLabel: $highLabel,
            calibrated: $prediction->calibratedWindow,
            band50Left: $band50Left,
            band50Width: $band50Width,
            band80Left: $band80Left,
            band80Width: $band80Width,
            dot: $dot,
            basisKey: $basisKey,
            basisParams: $basisParams,
            // The candidate model (v7) moves a first try by the player's taste for puzzles like this one
            // (CandidatePredictionCalculator::taste()); a repeat has no taste
            tuned: $full && $firstTry && $basis->modelVersion === ShownPredictionModel::CANDIDATE_VERSION,
            facts: $full ? $this->facts($prediction, $basis, $piecesCount, $range80 !== null, $lastSolveDate) : [],
            nextTry: $full ? $nextTry : null,
            nextTryRangeText: $full && $nextTry !== null ? $this->windowFormatter->range(PredictionWindowTwigExtension::windowOf($nextTry)) : null,
            nextTryText: $full && $nextTry !== null ? $this->windowFormatter->margin($nextTry->predictedSeconds) : null,
            full: $full,
        );
    }

    /**
     * Positions on the bar in percent: [50 % band left, width, 80 % band left, width, dot]. The scale holds both
     * windows (each is rounded on its own grid, so the 80 % range may not hold the shown 50 % window) plus padding.
     *
     * @return array{0: float, 1: float, 2: null|float, 3: null|float, 4: float}
     */
    public static function bar(PredictionWindow $window, null|PredictionWindow $range80, int $timeSeconds): array
    {
        $low = min($window->lowSeconds, $range80->lowSeconds ?? PHP_INT_MAX);
        $high = max($window->highSeconds, $range80->highSeconds ?? 0);
        $width = max(1, $high - $low);
        $padding = $width * ($range80 !== null ? self::SCALE_PADDING : self::PADDING_WITHOUT_RANGE80);
        $start = $low - $padding;
        $span = $width + 2 * $padding;

        $at = static fn (int $seconds): float => round(($seconds - $start) / $span * 100, 2);

        return [
            $at($window->lowSeconds),
            round($at($window->highSeconds) - $at($window->lowSeconds), 2),
            $range80 !== null ? $at($range80->lowSeconds) : null,
            $range80 !== null ? round($at($range80->highSeconds) - $at($range80->lowSeconds), 2) : null,
            max(self::DOT_MIN, min(self::DOT_MAX, $at($timeSeconds))),
        ];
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
     * Up to three facts for "Why?"
     *
     * @return list<RecapPredictionFact>
     */
    private function facts(TimePredictionResult $prediction, PredictionBasis $basis, int $piecesCount, bool $hasRange80, null|DateTimeImmutable $lastSolveDate): array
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
                $facts[] = new RecapPredictionFact(value: sprintf('≈ %d %%', $gain), labelKey: $prefix . 'expected_gain');
            }
        }

        if (!$prediction->isPersonalized) {
            $difficulty = $basis->difficulty ?? ($prediction->difficultyForPlayer > 0.0 ? $prediction->difficultyForPlayer : null);
            $source = $basis->difficultySource ?? $prediction->difficultySource;
            $k = $basis->kIndices ?? $prediction->kIndices;

            if ($difficulty !== null && $source !== null) {
                $percent = (int) round(($difficulty - 1.0) * 100);
                $from = match (true) {
                    $source === DifficultySource::Solves && $k !== null && $k > 0 => ['from_players', ['%count%' => $k]],
                    $source === DifficultySource::Image => ['from_picture', []],
                    default => ['from_few', []],
                };

                $average = abs($percent) < self::AVERAGE_WITHIN_PERCENT;
                $facts[] = new RecapPredictionFact(
                    value: $average ? $prefix . 'average_value' : sprintf('≈ %d %%', abs($percent)),
                    labelKey: $prefix . ($average ? 'average' : ($percent > 0 ? 'harder' : 'easier')),
                    params: ['%pieces%' => $piecesCount],
                    valueIsKey: $average,
                    subKey: $prefix . $from[0],
                    subParams: $from[1],
                );
            }
        }

        if ($prediction->calibratedWindow) {
            $facts[] = new RecapPredictionFact(
                value: $prefix . 'half_value',
                labelKey: $prefix . ($hasRange80 ? 'half_and_80' : 'half'),
                valueIsKey: true,
            );
        }

        return array_slice($facts, 0, 3);
    }
}
