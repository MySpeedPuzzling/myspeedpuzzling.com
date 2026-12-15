<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Model;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PaceTimelineLoader;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerBaselineCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\StatisticalInputsSql;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\CandidateFeatures;
use SpeedPuzzling\Web\Value\ImagePriorInput;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\SizeCurve;
use SpeedPuzzling\Web\Value\SolveConditions;
use SpeedPuzzling\Web\Value\TasteState;
use SpeedPuzzling\Web\Value\RepeatSkillModel;
use SpeedPuzzling\Web\Value\WindowBucket;

/**
 * The time-split acceptance measurement of the prediction model (Insights plan §3.6): everything fitted on what was
 * solved before the cut-off - the prior groups on the indices before it, tau, the thin-size rules and the window
 * calibration on the 12 months before it - and every first attempt and repeat after it predicted as of its own
 * moment (PredictionEngine). Read only; nothing is written.
 *
 * With the candidate (candidate(), `--candidate`): the candidate model (v4) fitted the same way, and every first try
 * after the cut-off predicted by the shown model (statistical), its side-by-side blend (the out-of-fold image estimate
 * as the prior) and the candidate, on the same rows - per k, size, pace source, prior type, experience and flag; the
 * repeats by the gap since the last solve. ablation() refits the candidate once without each of its parts.
 */
final readonly class PredictionEvaluator
{
    private const array K_LABELS = [[0, 0, '0'], [1, 2, '1-2'], [3, 4, '3-4'], [5, 9, '5-9'], [10, 19, '10-19'], [20, PHP_INT_MAX, '20+']];

    public function __construct(
        private Connection $connection,
        private PaceTimelineLoader $paceTimelineLoader,
        private PlayerBaselineCalculator $baselineCalculator,
        private TimePredictionCalculator $calculator,
        private PredictionModelFitter $fitter,
        private ClockInterface $clock,
        private CandidateModelFitter $candidateFitter = new CandidateModelFitter(),
        private CandidatePredictionCalculator $candidateCalculator = new CandidatePredictionCalculator(),
    ) {
    }

    /**
     * @return array{parameters: array<string, mixed>, first_try: list<array<string, int|float|string>>, repeat: list<array<string, int|float|string>>, seconds: float}
     */
    public function evaluate(DateTimeImmutable $fitBefore, null|DateTimeImmutable $until = null): array
    {
        $startedAt = microtime(true);
        $context = $this->prepare($fitBefore, withImageEstimates: false);
        [$cut, $end] = [(float) $fitBefore->getTimestamp(), $until !== null ? (float) $until->getTimestamp() : INF];
        $set = $context->set;
        $engine = $context->engine;
        $parameters = $context->parameters;

        $firstTry = new EvaluationGroups();

        foreach ($set->solved as $i => $solved) {
            // A 0-second time is no measurement (no log)
            if ($solved < $cut || $solved >= $end || $set->seconds[$i] <= 0) {
                continue;
            }

            $inputs = $engine->inputsFor($i, $context->priors);
            $todayRule = $inputs->kIndices >= TimePredictionCalculator::RATED_INDICES && $inputs->ownBaselineSeconds !== null;
            $prediction = $this->calculator->statistical($inputs, $parameters, allowPriorOnly: true);
            $group = PiecesGroup::fromPiecesCount((int) $set->pieces[$i]);
            $firstTry->count($todayRule);

            if ($prediction === null) {
                continue;
            }

            $seconds = (int) $set->seconds[$i];
            $k = $inputs->kIndices;
            $bucket = (string) $prediction->windowBucket;
            preg_match('/\|c(\d)\|/', $bucket, $consistency);

            $labels = ['with any prior (k >= 0)'];

            if ($k >= 1) {
                $labels[] = 'shown (k >= 1)';
                $labels[] = 'consistency quartile ' . (($consistency[1] ?? '0') + 1) . ' (k >= 1)';
                $labels[] = 'size ' . $group->value . ' (k >= 1)';
            }

            if ($k >= TimePredictionCalculator::RATED_INDICES) {
                $labels[] = 'rated puzzles (k >= 5)';
            }

            $labels[] = 'k bucket ' . match (WindowBucket::kBucket($k)) {
                0 => '0',
                1 => '1-4',
                5 => '5-19',
                default => '20+',
            };

            foreach ($labels as $label) {
                $firstTry->add($label, $seconds, $prediction->predictedSeconds, $prediction->rangeLowSeconds, $prediction->rangeHighSeconds, (int) $prediction->range80LowSeconds, (int) $prediction->range80HighSeconds);
            }
        }

        $repeat = new EvaluationGroups();
        $repeats = $context->repeats;

        foreach ($repeats->solved as $i => $solved) {
            if ($solved < $cut || $solved >= $end) {
                continue;
            }

            $spread = $repeats->spread[$i];
            $group = $repeats->group[$i];
            $predicted = $repeats->predicted[$i];
            $bucket = WindowBucket::repeat($spread, $parameters->repeatConsistencyEdges, $group);
            $window = TimePredictionCalculator::window((float) $predicted, $parameters->repeatSigma($spread), $parameters->quantilesFor($bucket));

            foreach (['all repeats', 'consistency quartile ' . ($bucket->consistency + 1), 'size ' . $group->value] as $label) {
                $repeat->add($label, $repeats->seconds[$i], $predicted, $window[1], $window[2], $window[0], $window[3]);
            }
        }

        return [
            'parameters' => $parameters->toArray(),
            'first_try' => $firstTry->report(),
            'repeat' => $repeat->report(),
            'seconds' => round(microtime(true) - $startedAt, 1),
        ];
    }

    /**
     * The shown model, its blend and the candidate on the same first tries (and repeats) after the cut-off.
     *
     * @return array{shown_parameters: array<string, mixed>, candidate_parameters: array<string, mixed>, first_try: list<array<string, int|float|string>>, repeat: list<array<string, int|float|string>>, repeat_v9: list<array<string, int|float|string>>, unboxed: list<array<string, int|float|string>>, seconds: float}
     */
    public function candidate(DateTimeImmutable $fitBefore, null|DateTimeImmutable $until = null, null|CandidateFeatures $features = null): array
    {
        $startedAt = microtime(true);
        $context = $this->prepare($fitBefore, withImageEstimates: true);
        [$candidateParameters, $tasteStates] = $this->fitCandidate($context, $features ?? CandidateFeatures::kept());
        [$cut, $end] = [(float) $fitBefore->getTimestamp(), $until !== null ? (float) $until->getTimestamp() : INF];
        $candidateEngine = $context->candidateEngine();
        $events = self::afterTheCut($context, $cut, $end);
        $selectionEdges = self::selectionEdges($context, $events);

        $groups = ['statistical' => new EvaluationGroups(), 'blend' => new EvaluationGroups(), 'candidate' => new EvaluationGroups()];
        // Unboxed first tries (outside the qualifying set): the shown model as it predicts them, the candidate with its offset
        $unboxedGroups = ['statistical' => new EvaluationGroups(), 'candidate' => new EvaluationGroups()];
        $unboxed = $context->unboxed;

        // In the order of the solves: the players' taste states move on with every first try after the cut, as the
        // daily fit's would (the unboxed first tries read them and add nothing, like in the fit)
        foreach ($events as [$unboxedTry, $i]) {
            if ($unboxedTry) {
                $u = $i;
                $inputs = CandidateModelFitter::unboxedInputs($context->candidateEngine(), $unboxed, $u, $context->priors, $context->imageEstimates, $candidateParameters)
                    ->withCandidateTaste($tasteStates[$unboxed->player[$u]] ?? null, $context->pictures[$unboxed->puzzle[$u]] ?? null);
                $statistical = $this->calculator->statistical($inputs->withImageEstimate(null), $context->parameters, allowPriorOnly: true);
                $candidate = $this->candidateCalculator->firstTry($inputs, $candidateParameters, new SolveConditions(unboxed: true, competition: $unboxed->competition[$u]));

                if ($statistical === null || $candidate === null) {
                    continue;
                }

                foreach (['statistical' => $statistical, 'candidate' => $candidate] as $name => $prediction) {
                    foreach (['unboxed first tries', 'unboxed · k ' . self::kLabel((int) $inputs->kIndices)] as $label) {
                        $unboxedGroups[$name]->add($label, $unboxed->seconds[$u], $prediction->predictedSeconds, $prediction->rangeLowSeconds, $prediction->rangeHighSeconds, (int) $prediction->range80LowSeconds, (int) $prediction->range80HighSeconds);
                    }
                }

                continue;
            }

            $predictions = $this->predictAll($context, $candidateParameters, $i, $tasteStates);

            if ($predictions === null) {
                continue;
            }

            [$statistical, $blend, $candidate, $labels] = $predictions;
            $labels[] = 'experience ' . EvaluationGroups::experienceBucket($candidateEngine->experienceOf($i));
            $labels[] = self::selectionLabel($context, $i, $selectionEdges);
            $seconds = (int) $context->set->seconds[$i];


            foreach (['statistical' => $statistical, 'blend' => $blend, 'candidate' => $candidate] as $name => $prediction) {
                foreach ($labels as $label) {
                    $groups[$name]->add($label, $seconds, $prediction->predictedSeconds, $prediction->rangeLowSeconds, $prediction->rangeHighSeconds, (int) $prediction->range80LowSeconds, (int) $prediction->range80HighSeconds);
                }
            }
        }

        $repeatGroups = ['statistical' => new EvaluationGroups(), 'candidate' => new EvaluationGroups(), 'v8' => new EvaluationGroups(), 'v9' => new EvaluationGroups(), 'v10' => new EvaluationGroups(), 'v11' => new EvaluationGroups()];
        // v9 and v10 against v8 on the same repeats (README "Candidate v9" / "Candidate v10": the flip rule reads this table)
        $correctionGroups = ['v8' => new EvaluationGroups(), 'v9' => new EvaluationGroups(), 'v10' => new EvaluationGroups(), 'v11' => new EvaluationGroups()];
        $repeats = $context->repeats;
        $shown = $context->parameters;

        foreach ($this->repeatsAfterTheCut($context, $candidateParameters, $cut, $end) as $i => [$statistical, $candidate, $v8, $labels]) {
            $v9 = $this->correctedOrV8($repeats, $i, $v8, $candidateParameters);
            $v10 = $this->correctedOrV8($repeats, $i, $v8, $candidateParameters, playerTerms: true);
            $v11 = $this->refinedOrV10($repeats, $i, $v8, $candidateParameters);

            foreach ($labels as $label) {
                $repeatGroups['statistical']->add($label, $repeats->seconds[$i], $statistical[0], $statistical[2], $statistical[3], $statistical[1], $statistical[4]);
                $repeatGroups['candidate']->add($label, $repeats->seconds[$i], $candidate->predictedSeconds, $candidate->rangeLowSeconds, $candidate->rangeHighSeconds, (int) $candidate->range80LowSeconds, (int) $candidate->range80HighSeconds);

                foreach (['v8' => $v8, 'v9' => $v9, 'v10' => $v10, 'v11' => $v11] as $name => $prediction) {
                    $repeatGroups[$name]->add($label, $repeats->seconds[$i], $prediction->predictedSeconds, $prediction->rangeLowSeconds, $prediction->rangeHighSeconds, (int) $prediction->range80LowSeconds, (int) $prediction->range80HighSeconds);
                    $correctionGroups[$name]->add($label, $repeats->seconds[$i], $prediction->predictedSeconds, $prediction->rangeLowSeconds, $prediction->rangeHighSeconds, (int) $prediction->range80LowSeconds, (int) $prediction->range80HighSeconds);
                }
            }
        }

        return [
            'shown_parameters' => $shown->toArray(),
            'candidate_parameters' => $candidateParameters->toArray(),
            'first_try' => EvaluationGroups::sideBySide($groups),
            'repeat' => EvaluationGroups::sideBySide($repeatGroups),
            'repeat_v9' => EvaluationGroups::sideBySide($correctionGroups),
            'unboxed' => EvaluationGroups::sideBySide($unboxedGroups),
            'seconds' => round(microtime(true) - $startedAt, 1),
        ];
    }

    /**
     * Every repeat after the cut-off with what the shown model ([centre, 80 low, 50 low, 50 high, 80 high]), the candidate
     * (v7) and v8 predicted for it as of its solve, and its evaluation labels - by its RepeatHistory row.
     *
     * @return iterable<int, array{0: array{0: int, 1: int, 2: int, 3: int, 4: int}, 1: TimePredictionResult, 2: TimePredictionResult, 3: list<string>}>
     */
    private function repeatsAfterTheCut(EvaluationContext $context, CandidateModelParameters $candidateParameters, float $cut, float $end): iterable
    {
        $repeats = $context->repeats;
        $shown = $context->parameters;
        $candidateEngine = $context->candidateEngine();

        foreach ($repeats->solved as $i => $solved) {
            if ($solved < $cut || $solved >= $end) {
                continue;
            }

            $spread = $repeats->spread[$i];
            $predicted = $repeats->predicted[$i];
            $bucket = WindowBucket::repeat($spread, $shown->repeatConsistencyEdges, $repeats->group[$i]);
            $window = TimePredictionCalculator::window((float) $predicted, $shown->repeatSigma($spread), $shown->quantilesFor($bucket));
            $candidate = $this->candidateCalculator->repeatWindow(
                new TimePredictionResult($predicted, $window[1], $window[2], 0.0, true),
                $spread,
                $repeats->group[$i],
                $repeats->gapDays[$i],
                $candidateParameters,
            );
            // v8 (RepeatSkillModel): the first-try view of the puzzle as of the solve; without the fitted model v7's repeat
            [$player, $puzzle, $pieces, $tracked] = [$repeats->player[$i], $repeats->puzzle[$i], $repeats->pieces[$i], $repeats->tracked[$i]];
            $view = $candidateParameters->repeatSkill !== null
                ? $this->candidateCalculator->firstTryView(CandidateModelFitter::inputsAt($candidateEngine, $player, $puzzle, $pieces, $solved, $tracked, $context->priors, $context->imageEstimates, $candidateParameters), $candidateParameters)
                : null;
            $v8 = $this->candidateCalculator->skillRepeat(new TimePredictionResult($predicted, $window[1], $window[2], 0.0, true), $view, $spread, $repeats->group[$i], $repeats->gapDays[$i], $repeats->previousSolves[$i], $candidateParameters) ?? $candidate;
            $gap = RepeatSkillModel::gapBucket($repeats->gapDays[$i]);
            $paceChange = self::paceChangeLabel($context, $player, $pieces, $solved, $tracked, $repeats->previousSolved[$i]);

            yield $i => [
                [$predicted, $window[0], $window[1], $window[2], $window[3]],
                $candidate,
                $v8,
                [
                    'all repeats',
                    'gap ' . $gap,
                    'gap ' . $gap . ' · ' . $paceChange,
                    'pace ' . $paceChange,
                    'attempt ' . RepeatSkillModel::attemptGroup($repeats->previousSolves[$i]),
                    'size ' . $repeats->group[$i]->value,
                    'attempts ' . self::attemptsLabel($repeats->previousSolves[$i]),
                    ...self::practiceLabels($repeats, $i),
                ],
            ];
        }
    }

    /**
     * Practice right before a break of 3 - 12 months: the slices where a model that reads the recent times expects too
     * much (E10, E11) - several solves within 60 days, and the last two within two weeks.
     *
     * @return list<string>
     */
    private static function practiceLabels(RepeatHistory $repeats, int $i): array
    {
        if ($repeats->gapDays[$i] < 90 || $repeats->gapDays[$i] >= 365) {
            return [];
        }

        return [
            ...($repeats->previousSolves[$i] >= 3 && ($repeats->span[$i] ?? INF) <= 60.0 ? ['3+ solves within 60 d, then 3-12 m off'] : []),
            ...(($repeats->previousGap[$i] ?? INF) <= 14.0 ? ['last two within 14 d, then 3-12 m off'] : []),
        ];
    }

    /**
     * Every repeat of the fit's window and after the cut-off, with what v8, v9, v10 and v11 - fitted before the cut-off -
     * predict for it and the inputs they read (the residual lab's rows, ai-opportunities/10-gap-experiments.md E10). The
     * rows before the cut-off are the fit's own (in sample), the ones from it on are honest.
     *
     * @return iterable<array<string, null|int|float|string>>
     */
    public function repeatRows(DateTimeImmutable $fitBefore, null|DateTimeImmutable $until = null): iterable
    {
        $context = $this->prepare($fitBefore, withImageEstimates: true);
        $cut = (float) $fitBefore->getTimestamp();
        [$parameters] = $this->fitCandidate($context, CandidateFeatures::kept());
        $repeats = $context->repeats;
        $engine = $context->candidateEngine();

        foreach ($this->repeatsAfterTheCut($context, $parameters, $context->from, $until !== null ? (float) $until->getTimestamp() : INF) as $i => [$statistical, $candidate, $v8]) {
            $inputs = $repeats->correctionInputs($i);
            $view = $this->candidateCalculator->firstTryView(CandidateModelFitter::inputsAt($engine, $repeats->player[$i], $repeats->puzzle[$i], $repeats->pieces[$i], $repeats->solved[$i], $repeats->tracked[$i], $context->priors, $context->imageEstimates, $parameters), $parameters);
            $row = [
                'player' => $repeats->player[$i],
                'puzzle' => $repeats->puzzle[$i],
                'solved' => $repeats->solved[$i],
                'tracked' => $repeats->tracked[$i],
                'after_cut' => $repeats->solved[$i] >= $cut ? 1 : 0,
                'seconds' => $repeats->seconds[$i],
                'statistical' => $statistical[0],
                'v7' => $candidate->predictedSeconds,
                'view' => $view?->predictedSeconds,
                'spread' => $repeats->spread[$i],
                'gap' => $repeats->gapDays[$i],
                'previous_solves' => $repeats->previousSolves[$i],
                'solo' => $repeats->soloSolves[$i],
                'groups' => $repeats->groupSolves[$i],
                'brand' => $inputs->brandId,
                'pieces' => $repeats->pieces[$i],
                'size' => $repeats->group[$i]->value,
                'bias' => $inputs->bias,
                'long_miss' => $inputs->longMiss,
            ];
            $predictions = ['v8' => $v8, 'v9' => $this->correctedOrV8($repeats, $i, $v8, $parameters), 'v10' => $this->correctedOrV8($repeats, $i, $v8, $parameters, playerTerms: true), 'v11' => $this->refinedOrV10($repeats, $i, $v8, $parameters)];

            foreach ($predictions as $name => $prediction) {
                $row[$name] = $prediction->predictedSeconds;
                $row[$name . '_l50'] = $prediction->rangeLowSeconds;
                $row[$name . '_h50'] = $prediction->rangeHighSeconds;
                $row[$name . '_l80'] = $prediction->range80LowSeconds;
                $row[$name . '_h80'] = $prediction->range80HighSeconds;
            }

            yield $row;
        }
    }

    /**
     * Every first try of the fit's window and after the cut-off, with what the candidate (v7) - fitted before the cut-off -
     * predicts for it as of its solve and the window's inputs (the own-benchmark lab's rows, ai-opportunities/10-gap-experiments.md
     * E12). The taste states are replayed from the window's start, so every row reads only what was known before it; the rows
     * before the cut-off still share the fit's parameters (in sample).
     *
     * @return iterable<array<string, null|int|float|string>>
     */
    public function firstTryRows(DateTimeImmutable $fitBefore, null|DateTimeImmutable $until = null): iterable
    {
        $context = $this->prepare($fitBefore, withImageEstimates: true);
        $cut = (float) $fitBefore->getTimestamp();
        [$parameters] = $this->fitCandidate($context, CandidateFeatures::kept());
        $engine = $context->candidateEngine();
        $set = $context->set;
        $tasteStates = [];

        foreach (self::afterTheCut($context, $context->from, $until !== null ? (float) $until->getTimestamp() : INF, withUnboxed: false) as [, $i]) {
            $predictions = $this->predictAll($context, $parameters, $i, $tasteStates);

            if ($predictions === null) {
                continue;
            }

            [$statistical, , $candidate] = $predictions;
            $pace = CandidatePredictionCalculator::pace(CandidateModelFitter::inputsFor($engine, $i, $context->priors, $context->imageEstimates, $parameters), $parameters);

            yield [
                'player' => (string) $set->player[$i],
                'puzzle' => (string) $set->puzzle[$i],
                'solved' => $set->solved[$i],
                'tracked' => $set->tracked[$i],
                'after_cut' => $set->solved[$i] >= $cut ? 1 : 0,
                'seconds' => (int) $set->seconds[$i],
                'pieces' => (int) $set->pieces[$i],
                'size' => PiecesGroup::fromPiecesCount((int) $set->pieces[$i])->value,
                'k' => $candidate->kIndices,
                'difficulty' => $candidate->difficultyForPlayer,
                'experience' => $engine->experienceOf($i),
                'spread' => $pace[2] ?? null,
                'pace_source' => $candidate->paceSource?->value,
                'statistical' => $statistical->predictedSeconds,
                'v7' => $candidate->predictedSeconds,
                'v7_l50' => $candidate->rangeLowSeconds,
                'v7_h50' => $candidate->rangeHighSeconds,
                'v7_l80' => $candidate->range80LowSeconds,
                'v7_h80' => $candidate->range80HighSeconds,
            ];
        }
    }

    /**
     * v9 of a repeat (RepeatCorrectionModel on v8's) - v8's where the fit has no v9 correction; $playerTerms = v10's
     * (v8's where the fit has no v10 correction).
     */
    private function correctedOrV8(RepeatHistory $repeats, int $i, TimePredictionResult $v8, CandidateModelParameters $parameters, bool $playerTerms = false): TimePredictionResult
    {
        if (($playerTerms ? $parameters->repeatCorrectionV10 : $parameters->repeatCorrection) === null || !$repeats->hasVolumes()) {
            return $v8;
        }

        $corrected = $playerTerms
            ? $this->candidateCalculator->playerCorrectedRepeat($v8, $repeats->correctionInputs($i), $parameters)
            : $this->candidateCalculator->correctedRepeat($v8, $repeats->correctionInputs($i), $parameters);

        return $corrected ?? $v8;
    }

    /**
     * v11 of a repeat (RepeatRefinementModel on v10's) - v10's where the fit has no refinement.
     */
    private function refinedOrV10(RepeatHistory $repeats, int $i, TimePredictionResult $v8, CandidateModelParameters $parameters): TimePredictionResult
    {
        $v10 = $this->correctedOrV8($repeats, $i, $v8, $parameters, playerTerms: true);

        $inputs = $parameters->repeatCorrectionV10 !== null && $repeats->hasVolumes() ? $repeats->refinementInputs($i) : null;

        return $inputs !== null ? $this->candidateCalculator->refinedRepeat($v10, $inputs, $parameters) ?? $v10 : $v10;
    }

    private static function attemptsLabel(int $previousSolves): string
    {
        return match (true) {
            $previousSolves <= 1 => '1 earlier',
            $previousSolves <= 3 => '2-3 earlier',
            default => '4+ earlier',
        };
    }

    /**
     * The player's pace change at the repeat's size since their previous solve of the puzzle (their pace-history row
     * with its drift, as of each moment): the evaluation's slices of the repeats ("no earlier pace" = no row then).
     */
    private static function paceChangeLabel(EvaluationContext $context, string $player, int $pieces, float $solved, float $tracked, null|float $previousSolved): string
    {
        $engine = $context->engine;
        $paceAt = static function (float $moment, float $trackedAt) use ($engine, $player, $pieces): null|float {
            $row = $engine->timeline->directRowBefore($player, $pieces, $moment, $trackedAt);

            if ($row === null || $row['baseline'] <= 0) {
                return null;
            }

            return log($row['baseline']) + ($engine->stateAt($player . '|' . $pieces, $moment, $trackedAt)[0] ?? 0.0);
        };

        $then = $previousSolved !== null ? $paceAt($previousSolved, $previousSolved) : null;
        $now = $paceAt($solved, $tracked);

        if ($then === null || $now === null) {
            return 'no earlier pace';
        }

        $change = $now - $then;

        return match (true) {
            $change < log(0.85) => 'faster > 15 %',
            $change < log(0.95) => 'faster 5-15 %',
            $change <= log(1.05) => 'same pace',
            default => 'slower > 5 %',
        };
    }

    /**
     * The candidate fitted once with every part and once without each part (the review's proposals), measured on the
     * same first tries after the cut-off: MAE per k bucket and overall, 50 / 80 % hits.
     *
     * @param list<string> $only measure only without these parts (empty = every part)
     * @return array{rows: list<array<string, int|float|string>>, repeat_rows: list<array<string, int|float|string>>, seconds: float}
     */
    public function ablation(DateTimeImmutable $fitBefore, null|DateTimeImmutable $until = null, array $only = []): array
    {
        $startedAt = microtime(true);
        $context = $this->prepare($fitBefore, withImageEstimates: true);
        [$cut, $end] = [(float) $fitBefore->getTimestamp(), $until !== null ? (float) $until->getTimestamp() : INF];
        // v9's, v10's and v11's parts change no first try: they are measured on the repeats below, refitting only their model
        $allRepeatParts = [...CandidateFeatures::REPEAT_CORRECTION, ...CandidateFeatures::REPEAT_REFINEMENT];
        // v12's are measured on their own (--own-record)
        $firstTryParts = array_values(array_diff($only !== [] ? $only : array_keys(CandidateFeatures::NAMES), $allRepeatParts, CandidateFeatures::OWN_RECORD));
        $repeatParts = array_values(array_intersect($only !== [] ? $only : $allRepeatParts, $allRepeatParts));
        $variants = $only === [] || $firstTryParts !== [] ? ['all parts' => CandidateFeatures::all()] : [];

        foreach ($firstTryParts as $name) {
            $variants['without ' . $name] = CandidateFeatures::without([$name]);
        }

        $rows = [];
        $baseRows = null;

        foreach ($variants as $variant => $features) {
            [$parameters, $tasteStates] = $this->fitCandidate($context, $features);
            $groups = ['statistical' => new EvaluationGroups(), 'blend' => new EvaluationGroups(), 'candidate' => new EvaluationGroups()];

            foreach (self::afterTheCut($context, $cut, $end, withUnboxed: false) as [, $i]) {
                $predictions = $this->predictAll($context, $parameters, $i, $tasteStates);

                if ($predictions === null) {
                    continue;
                }

                [$statistical, $blend, $candidate, $labels] = $predictions;
                $kLabel = array_values(array_filter($labels, static fn (string $label): bool => str_starts_with($label, 'k ')))[0];
                $seconds = (int) $context->set->seconds[$i];

                foreach (['statistical' => $statistical, 'blend' => $blend, 'candidate' => $candidate] as $name => $prediction) {
                    if ($baseRows !== null && $name !== 'candidate') {
                        continue;
                    }

                    foreach (['all', $kLabel] as $label) {
                        $groups[$name]->add($label, $seconds, $prediction->predictedSeconds, $prediction->rangeLowSeconds, $prediction->rangeHighSeconds, (int) $prediction->range80LowSeconds, (int) $prediction->range80HighSeconds);
                    }
                }
            }

            if ($baseRows === null) {
                $baseRows = true;
                $rows[] = ['variant' => 'shown (statistical v3)', ...$groups['statistical']->compact()];
                $rows[] = ['variant' => 'shown blend (v3 + image)', ...$groups['blend']->compact()];
            }

            $rows[] = ['variant' => 'candidate ' . $variant, ...$groups['candidate']->compact()];
        }

        return ['rows' => $rows, 'repeat_rows' => $repeatParts !== [] ? $this->repeatAblation($context, $repeatParts, $cut, $end) : [], 'seconds' => round(microtime(true) - $startedAt, 1)];
    }

    /**
     * v9's parts (CandidateFeatures::REPEAT_CORRECTION): the candidate fitted once with the daily fit's parts, then only
     * v9's correction refitted on v8's window residuals without each part (v9_recency off = flat weights) - every variant
     * against v8 on the same repeats after the cut-off: MAE, median bias, 50 / 80 % hits per gap bucket and attempt group.
     *
     * @param list<string> $parts
     * @return list<array<string, int|float|string>>
     */
    private function repeatAblation(EvaluationContext $context, array $parts, float $cut, float $end): array
    {
        /** @var array<int, float> $shifts */
        $shifts = [];
        [$parameters] = $this->fitCandidate($context, CandidateFeatures::kept(), static function (array $fitted) use (&$shifts): void {
            /** @var array<int, float> $fitted */
            $shifts = $fitted;
        });
        // Every part (a part moved to CandidateFeatures::NOT_KEPT stays measurable), the daily fit's, each one less of the
        // model it belongs to: v9's correction, v10's (CandidateFeatures::PLAYER_TERMS) or v11's refinement (REPEAT_REFINEMENT)
        $variants = [
            'v9 all parts' => [CandidateFeatures::all(), 9],
            'v9 (daily parts)' => [CandidateFeatures::kept(), 9],
            'v10 (daily parts)' => [CandidateFeatures::kept(), 10],
            'v11 all parts' => [CandidateFeatures::all(), 11],
            'v11 (daily parts)' => [CandidateFeatures::kept(), 11],
        ];

        foreach ($parts as $name) {
            $version = match (true) {
                in_array($name, CandidateFeatures::REPEAT_REFINEMENT, true) => 11,
                in_array($name, CandidateFeatures::PLAYER_TERMS, true) => 10,
                default => 9,
            };
            $variants['v' . $version . ' without ' . $name] = [CandidateFeatures::without([...CandidateFeatures::NOT_KEPT, $name]), $version];
        }

        $fitted = [];

        foreach ($variants as $variant => [$features, $version]) {
            $fitted[$variant] = [$version === 11
                ? $this->candidateFitter->fitRepeatRefinement($context->repeats, $shifts, $parameters, $features, $cut)[0]
                : $this->candidateFitter->fitRepeatCorrection($context->repeats, $shifts, $parameters, $features, $cut, playerTerms: $version === 10)[0], $version];
        }

        $groups = ['v8' => new EvaluationGroups()];

        foreach (array_keys($variants) as $variant) {
            $groups[$variant] = new EvaluationGroups();
        }

        $repeats = $context->repeats;

        foreach ($this->repeatsAfterTheCut($context, $parameters, $cut, $end) as $i => [, , $v8, $labels]) {
            $labels = array_values(array_filter($labels, static fn (string $label): bool => !str_contains($label, '·') && !str_starts_with($label, 'pace ')));
            $predictions = ['v8' => $v8];

            foreach ($fitted as $variant => [$variantParameters, $version]) {
                $predictions[$variant] = $version === 11
                    ? $this->refinedOrV10($repeats, $i, $v8, $variantParameters)
                    : $this->correctedOrV8($repeats, $i, $v8, $variantParameters, playerTerms: $version === 10);
            }

            foreach ($predictions as $name => $prediction) {
                foreach ($labels as $label) {
                    $groups[$name]->add($label, $repeats->seconds[$i], $prediction->predictedSeconds, $prediction->rangeLowSeconds, $prediction->rangeHighSeconds, (int) $prediction->range80LowSeconds, (int) $prediction->range80HighSeconds);
                }
            }
        }

        return EvaluationGroups::sideBySide($groups);
    }

    private function prepare(DateTimeImmutable $fitBefore, bool $withImageEstimates): EvaluationContext
    {
        $cut = (float) $fitBefore->getTimestamp();
        $timeline = $this->paceTimelineLoader->all();
        $set = FirstAttemptSet::build($this->baselineCalculator->iterateQualifyingFirstAttempts(paceOrder: true), $timeline);
        $engine = new PredictionEngine($set, $timeline, $this->calculator);
        $engine->computeAsOfDifficulty();

        /** @var array<string, null|string> $manufacturers */
        $manufacturers = $this->connection->fetchAllKeyValue(
            'SELECT id, CASE WHEN ' . StatisticalInputsSql::NOT_SECRET . ' THEN manufacturer_id END FROM puzzle p',
            // Secret at the real present, not as of $fitBefore: a puzzle secret today stays out of every fit made today
            ['now' => $this->clock->now()->format('Y-m-d H:i:s')],
        );
        $priors = PriorLookup::fit($set, $manufacturers, $cut);
        $from = (float) $fitBefore->modify('-' . PredictionModelRecalculator::FIT_WINDOW_MONTHS . ' months')->getTimestamp();
        // v9's inputs only for the candidate's measurements (the statistical one reads none of them)
        $repeats = RepeatHistory::load($this->connection, $from, withVolumes: $withImageEstimates, now: $this->clock->now(), withSpan: $withImageEstimates);
        $imageEstimates = $withImageEstimates ? $this->outOfFoldImageEstimates() : [];

        $parameters = $this->fitter->fit($engine, $priors, $repeats, $from, $cut, $fitBefore, $imageEstimates);

        return new EvaluationContext(
            $set,
            $engine,
            $priors,
            $repeats,
            $parameters,
            $imageEstimates,
            $from,
            $cut,
            $fitBefore,
            $withImageEstimates ? AttemptFlags::load($this->connection, $this->baselineCalculator, $set) : AttemptFlags::fromList([]),
            $withImageEstimates ? UnboxedFirstTries::load($this->connection) : UnboxedFirstTries::none(),
            $withImageEstimates ? PictureFactorsLookup::load($this->connection, $this->clock->now()) : [],
        );
    }

    /**
     * The candidate fitted before the cut-off, and every player's taste state at its end (what the stored states would
     * be: the window's first tries).
     *
     * @return array{0: CandidateModelParameters, 1: array<string, TasteState>}
     */
    private function fitCandidate(EvaluationContext $context, CandidateFeatures $features, null|\Closure $repeatShiftsSink = null): array
    {
        $candidate = $context->candidateEngine();
        $states = [];
        $parameters = $this->candidateFitter->fit(
            $candidate,
            $context->priors,
            $context->repeats,
            $context->from,
            $context->cut,
            $context->fitBefore,
            $context->imageEstimates,
            $context->parameters,
            $features,
            $context->unboxed,
            $context->pictures,
            static function (string $player, float $solved, float $tracked, TasteState $state) use (&$states): void {
                $states[$player] = $state;
            },
            selectionLabels: true,
            repeatShiftsSink: $repeatShiftsSink,
        );

        return [$parameters, $states];
    }

    /**
     * The first tries (and unboxed first tries) solved from the cut-off on, in the order of their moments: [unboxed,
     * index].
     *
     * @return list<array{0: bool, 1: int}>
     */
    private static function afterTheCut(EvaluationContext $context, float $cut, float $end, bool $withUnboxed = true): array
    {
        $set = $context->set;
        $events = [];

        foreach ($set->solved as $i => $solved) {
            if ($solved >= $cut && $solved < $end && $set->seconds[$i] > 0) {
                $events[] = [$solved, $set->tracked[$i], false, $i];
            }
        }

        if ($withUnboxed) {
            foreach ($context->unboxed->solved as $u => $solved) {
                if ($solved >= $cut && $solved < $end) {
                    $events[] = [$solved, $context->unboxed->tracked[$u], true, $u];
                }
            }
        }

        usort($events, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1] ?: $a[2] <=> $b[2] ?: $a[3] <=> $b[3]);

        return array_map(static fn (array $event): array => [$event[2], $event[3]], $events);
    }

    /**
     * The shown model's, the blend's and the candidate's prediction of the attempt, and its labels - null when any of
     * them has none (the comparison is on the same rows).
     *
     * @param array<string, TasteState> $tasteStates the players' taste states so far - moved on by this first try
     * @return null|array{0: TimePredictionResult, 1: TimePredictionResult, 2: TimePredictionResult, 3: list<string>}
     */
    private function predictAll(EvaluationContext $context, CandidateModelParameters $candidateParameters, int $i, array &$tasteStates = []): null|array
    {
        $engine = $context->engine;
        $inputs = $engine->inputsFor($i, $context->priors);
        $estimate = $context->imageEstimates[(string) $context->set->puzzle[$i]] ?? null;
        [$statistical, , $blend] = $this->calculator->sideBySide($inputs, $estimate, $context->parameters);
        $blend ??= $statistical;
        $candidateEngine = $context->candidateEngine();
        $player = (string) $context->set->player[$i];
        $picture = $context->pictures[(string) $context->set->puzzle[$i]] ?? null;
        $conditions = CandidateModelFitter::conditionsFor($candidateEngine, $i);
        $candidateInputs = CandidateModelFitter::inputsFor($candidateEngine, $i, $context->priors, $context->imageEstimates, $candidateParameters)
            ->withCandidateTaste($tasteStates[$player] ?? null, $picture);
        $candidate = $this->candidateCalculator->firstTry($candidateInputs, $candidateParameters, $conditions);

        // The player's taste state moves on with this first try's residual against the centre without the taste
        $taste = $candidateParameters->taste;

        if ($candidate !== null && $taste !== null && $candidateParameters->features()->on('taste')) {
            [$term] = CandidatePredictionCalculator::taste($candidateInputs, $candidateParameters, $conditions->competition, $candidate->logDifficulty);
            $residual = log((int) $context->set->seconds[$i] / $candidate->predictedSeconds) + $term;
            $tasteStates[$player] = ($tasteStates[$player] ?? $taste->initialState())->with(
                $taste->vector($picture, (int) $context->set->pieces[$i]),
                max(-TasteFitter::RESIDUAL_CLIP, min(TasteFitter::RESIDUAL_CLIP, $residual)),
                $conditions->competition,
                $candidate->logDifficulty,
            );
        }

        if ($statistical === null || $blend === null || $candidate === null) {
            return null;
        }

        $k = $inputs->kIndices;
        $group = PiecesGroup::fromPiecesCount((int) $context->set->pieces[$i]);
        $flags = $context->flags->of($i);
        $labels = ['all', 'k ' . self::kLabel($k), 'size ' . $group->value, 'pace ' . ($candidate->paceSource->value ?? '-')];

        if ($k <= 4) {
            $labels[] = sprintf('k %s · prior %s', $k === 0 ? '0' : '1-4', $estimate !== null ? 'image' : ($candidate->priorLog !== null ? 'brand' : 'none'));
        }

        if ($k >= TimePredictionCalculator::RATED_INDICES && $candidateInputs->candidateEvidence !== null) {
            $dispersion = $candidateInputs->candidateEvidence->dispersion($candidateParameters->dispersionShrink);
            $labels[] = 'dispersion ' . match (true) {
                $dispersion <= 0.0 => '0',
                $dispersion < 0.003 => '< 0.003',
                $dispersion < 0.008 => '0.003-0.008',
                $dispersion < 0.02 => '0.008-0.02',
                default => '>= 0.02',
            } . ' (k >= 5)';
        }

        // The size curve's groups: what the shown pace rests on, the player's first tries at the size before, and for a
        // size without an own pace the distance from 500
        $own = (int) $context->set->position[$i] - 1;
        $labels[] = 'shown pace ' . ($statistical->paceSource->value ?? '-');
        $labels[] = 'own first tries at the size ' . match (true) {
            $own === 0 => '0',
            $own <= 2 => '1-2',
            $own <= 4 => '3-4',
            $own <= 9 => '5-9',
            $own <= 19 => '10-19',
            $own <= 49 => '20-49',
            default => '50+',
        };

        if ($own < 5) {
            $labels[] = sprintf('no own pace · distance band %d · %s', SizeCurve::distanceBand((int) $context->set->pieces[$i]), $own === 0 ? 'never solved the size' : '1-4 own first tries');
        }

        if ($group === PiecesGroup::Thousand) {
            $labels[] = 'size pieces_1000 · pace ' . ($candidate->paceSource->value ?? '-');
        }

        $labels[] = sprintf('size %s · k %s', $group->value, match (true) {
            $k === 0 => '0',
            $k <= 4 => '1-4',
            default => '5+',
        });
        $labels[] = 'k ' . match (true) {
            $k === 0 => '0',
            $k <= 4 => '1-4',
            default => '5+',
        } . ' (all)';

        foreach ([AttemptFlags::UNFLAGGED => 'unflagged', AttemptFlags::AFTER_GROUP => 'after own pair/team solve', AttemptFlags::COMMENTED => 'with a comment', AttemptFlags::COMPETITION => 'competition'] as $flag => $name) {
            if (($flags & $flag) !== 0) {
                $labels[] = 'flag ' . $name;
            }
        }

        return [$statistical, $blend, $candidate, $labels];
    }

    /**
     * The deciles of what the players pick (the decay-weighted mean log difficulty of their first tries at the size before
     * the predicted one - CandidateEngine::$selection, from the raw indices, the same with adjusted_pace on or off) over
     * the first tries after the cut that have one: 9 edges.
     *
     * @param list<array{0: bool, 1: int}> $events
     * @return list<float>
     */
    private static function selectionEdges(EvaluationContext $context, array $events): array
    {
        $values = [];

        foreach ($events as [$unboxed, $i]) {
            $selection = $unboxed ? null : self::selectionOf($context, $i);

            if ($selection !== null) {
                $values[] = $selection;
            }
        }

        if (count($values) < 10) {
            return [];
        }

        sort($values);
        $edges = [];

        for ($decile = 1; $decile <= 9; $decile++) {
            $edges[] = PredictionModelFitter::quantile($values, $decile / 10);
        }

        return $edges;
    }

    private static function selectionOf(EvaluationContext $context, int $i): null|float
    {
        $set = $context->set;

        return $context->candidateEngine()->selection?->selectionAt($set->player[$i] . '|' . $set->pieces[$i], $set->solved[$i], $set->tracked[$i]);
    }

    /**
     * @param list<float> $edges
     */
    private static function selectionLabel(EvaluationContext $context, int $i, array $edges): string
    {
        $selection = self::selectionOf($context, $i);

        if ($selection === null || $edges === []) {
            return 'selection: no pace at the size';
        }

        $decile = 1;

        foreach ($edges as $edge) {
            if ($selection > $edge) {
                $decile++;
            }
        }

        return sprintf('selection decile %02d (1 = easiest picks)', $decile);
    }

    /**
     * Out-of-fold estimates of the puzzles' current pictures - the side-by-side predictors' reconstruction rule.
     *
     * @return array<string, ImagePriorInput>
     */
    private function outOfFoldImageEstimates(): array
    {
        $estimates = [];
        $rows = $this->connection->iterateAssociative('
            SELECT p.id, ' . StatisticalInputsSql::IMAGE_ESTIMATE_COLUMNS . '
            FROM puzzle p
            ' . StatisticalInputsSql::imageEstimateJoins(outOfFoldOnly: true) . '
            WHERE img.puzzle_id IS NOT NULL
        ', ['now' => $this->clock->now()->format('Y-m-d H:i:s')]);

        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $estimate = ImagePriorInput::fromRow($row);

            if ($estimate !== null && is_string($row['id'])) {
                $estimates[$row['id']] = $estimate;
            }
        }

        return $estimates;
    }


    private static function kLabel(int $k): string
    {
        foreach (self::K_LABELS as [$low, $high, $label]) {
            if ($k >= $low && $k <= $high) {
                return $label;
            }
        }

        return '20+';
    }
}
