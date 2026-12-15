<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Model;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use DateTimeImmutable;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Prior\ImageEstimatePrior;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\CandidateEvidence;
use SpeedPuzzling\Web\Value\CandidateFeatures;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\ImagePriorInput;
use SpeedPuzzling\Web\Value\PaceSource;
use SpeedPuzzling\Web\Value\PictureDispersionModel;
use SpeedPuzzling\Web\Value\PictureFactors;
use SpeedPuzzling\Web\Value\PictureLookalikes;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\RepeatCorrectionModel;
use SpeedPuzzling\Web\Value\RepeatRefinementModel;
use SpeedPuzzling\Web\Value\RepeatSkillModel;
use SpeedPuzzling\Web\Value\SizeCurve;
use SpeedPuzzling\Web\Value\PredictionModelParameters;
use SpeedPuzzling\Web\Value\SolveConditions;
use SpeedPuzzling\Web\Value\StatisticalPredictionInputs;
use SpeedPuzzling\Web\Value\TasteState;
use SpeedPuzzling\Web\Value\WindowBucket;
use SplFixedArray;
use Throwable;

/**
 * Fits the candidate model (v4, CandidateModelParameters) on the attempts solved in a window, each as of its own moment
 * (PredictionEngine + CandidateEngine) - after the shown model's fit (its drift, spread and thin-size rules are shared):
 *
 * 1. index noise: the squared deviation of every index from the mean of the puzzle's other indices (puzzles with
 *    MINIMUM_NOISE_INDICES indices before the end of the window), non-negative least squares on [spread², 1 ÷ q, 1,
 *    indirect pace, the flags];
 * 1b. v7, the difficulty-adjusted pace (adjustPace(), AdjustedPace): the paces on the average puzzle and the puzzles'
 *    difficulty as a fixed point, the indices read against it from then on;
 * 2. the puzzle-weighted brand prior's pseudo-count (grid, first tries at puzzles without indices);
 * 3. a variance per prior type (grid, first tries at puzzles with 0-9 indices): the posterior's mean error is least;
 *    an image estimate's own variance from its 80 % interval (v6, IMAGE_INTERVAL_EXPONENT);
 * 4. centre offsets: the median residual per key (CandidatePredictionCalculator::offsetKeys()), shrunk; then the
 *    taste factor on what they leave (TasteFitter, v5);
 * 5. first-try window: sigma² regressed on [spread², posterior variance, size groups, pace sources, dispersion, the
 *    taste term's variance] around the centre with the taste term as of each first try; the
 *    competition scale; standardised-residual quantiles per key; the k = 0 picture term (v6, fitPictureDispersion());
 *    the unboxed offset and its own variance (v6, fitUnboxed());
 * 6. repeats: sigma² on [spread², 1, gap buckets], a median offset per gap bucket, quantiles per key with the gap.
 */
final readonly class CandidateModelFitter
{
    public const int MINIMUM_NOISE_INDICES = 10;
    public const array PRIOR_VARIANCE_GRID = [0.002, 0.003, 0.004, 0.005, 0.006, 0.008, 0.01, 0.0125, 0.015, 0.02, 0.025, 0.03, 0.04, 0.05, 0.07, 0.1, 0.15];
    public const array BRAND_PSEUDO_GRID = [1.0, 2.0, 3.0, 5.0, 10.0];
    public const int PRIOR_MAX_K = 9;
    /** v6: how much of the image estimate's own interval its prior variance follows (fitPriorVariances()) */
    public const float IMAGE_INTERVAL_EXPONENT = 0.5;
    /** v6: the ridge of the picture term's regression on standardised numbers (fitPictureDispersion()) */
    public const float PICTURE_DISPERSION_RIDGE = 100.0;
    /** v7: rounds of the adjusted pace's fixed point (adjustPace()) - 1, 2, 3 measured -3.92 / -3.93 / -3.81 % (June), 2 the best on April (README "Candidate v7") */
    public const int ADJUSTED_PACE_ITERATIONS = 2;

    private const int MINIMUM_SAMPLES = 500;
    private const int MINIMUM_KEY_SAMPLES = 200;
    private const int OFFSET_SHRINK = 200;
    private const int MINIMUM_SIZE_TERM_SAMPLES = 200;
    private const float RESIDUAL_CLIP = 1.0;
    private const float NOISE_CLIP = 1.0;
    private const int MINIMUM_UNBOXED_SAMPLES = 100;
    private const int UNBOXED_SHRINK = 50;
    private const array UNBOXED_SCALE_GRID = [1.0, 1.25, 1.5, 1.75, 2.0, 2.5, 3.0, 4.0];
    /** v9 (fitRepeatCorrection()): rounds of the continuous terms' fit and the two offset sets, the κ grid, the samples an offset needs */
    private const int CORRECTION_BACKFIT_ROUNDS = 3;
    private const array CORRECTION_KAPPA_GRID = [3, 10, 30, 100, 300, 1000, 3000];
    private const int CORRECTION_MINIMUM_BUCKET_SAMPLES = 50;
    private const int CORRECTION_MINIMUM_BRAND_SAMPLES = 20;
    private const array UNBOXED_VARIANCE_GRID = [0.0, 0.0025, 0.005, 0.0075, 0.01, 0.0125, 0.015, 0.02, 0.025, 0.03, 0.04, 0.05, 0.065, 0.08];

    public function __construct(
        private CandidatePredictionCalculator $calculator = new CandidatePredictionCalculator(),
        private SizeCurveFitter $sizeCurveFitter = new SizeCurveFitter(),
        private TasteFitter $tasteFitter = new TasteFitter(),
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Per first try of the samples: its piece count, ln t - its posterior log difficulty, the solver's direct rows at
     * every size and their 1-4 first tries at the size (SizeCurveFitter).
     *
     * @param \Closure(string, int): array{0: null|float, 1: null|float} $priorsOf
     * @return iterable<array{0: int, 1: float, 2: list<array{0: int, 1: int, 2: float, 3: float, 4: int}>, 3: null|array{0: int, 1: float}, 4: int}>
     */
    private function sizeCurveInputs(CandidateSamples $samples, CandidateEngine $candidate, \Closure $priorsOf, CandidateModelParameters $parameters): iterable
    {
        $set = $candidate->engine->set;

        for ($s = 0, $count = $samples->count(); $s < $count; $s++) {
            $i = $samples->attempt($s);
            [$player, $pieces, $solved, $tracked] = [$set->player[$i], $set->pieces[$i], $set->solved[$i], $set->tracked[$i]];
            yield [
                $pieces,
                log($set->seconds[$i]) - $this->logDifficulty($samples, $s, $parameters)[0],
                $candidate->paceRowsAt($player, $solved, $tracked),
                $candidate->fewAt($player, $pieces, $solved, $tracked, self::logDifficultyAt($candidate, $solved, $tracked, $priorsOf, $parameters)),
                SizeCurveFitter::foldOf($player),
            ];
        }
    }

    /**
     * A puzzle's candidate log difficulty as known at a moment (the evidence before it, its prior) - the own first tries
     * of the size curve. One moment for every first try (the fit's / the evaluation's cut-off: no index after it is
     * read; the live path uses the current one), cached per puzzle in the engine.
     *
     * @param \Closure(string, int): array{0: null|float, 1: null|float} $priorsOf puzzle, pieces => [image estimate, brand prior] (priorsOf())
     * @return callable(string, int): ?float
     */
    public static function logDifficultyAt(CandidateEngine $candidate, float $solved, float $tracked, \Closure $priorsOf, CandidateModelParameters $parameters): callable
    {
        $solved = $candidate->fewMoment ?? $solved;
        $tracked = $candidate->fewMoment ?? $tracked;

        return static function (string $puzzle, int $pieces) use ($candidate, $solved, $tracked, $priorsOf, $parameters): float {
            if (!isset($candidate->fewDifficulty[$puzzle])) {
                [$imageLog, $brandLog] = $priorsOf($puzzle, $pieces);
                $candidate->fewDifficulty[$puzzle] = CandidatePredictionCalculator::puzzleLogDifficulty($candidate->evidenceAt($puzzle, $solved, $tracked, $parameters), $imageLog, $brandLog, $parameters);
            }

            return $candidate->fewDifficulty[$puzzle];
        };
    }

    /**
     * A puzzle's priors for the size curve's own first tries: [its image estimate, its candidate brand prior].
     *
     * @param array<string, ImagePriorInput> $imageEstimates
     * @return \Closure(string, int): array{0: null|float, 1: null|float}
     */
    public static function priorsOf(PriorLookup $priors, array $imageEstimates, CandidateModelParameters $parameters): \Closure
    {
        return static fn (string $puzzle, int $pieces): array => [
            ($imageEstimates[$puzzle] ?? null)?->logDifficulty,
            $priors->puzzleWeightedBrandPrior($puzzle, $pieces, $parameters->brandPseudoPuzzles),
        ];
    }

    /**
     * The whole fit in one call (the time-split evaluation): begin(), sample(), fitNoise(), addEvidence(), fitSizeCurve(),
     * finish() - the daily
     * fit (CandidateModelRecalculator) calls them one by one and releases what the next ones no longer read.
     *
     * @param RepeatHistory|\Closure(): RepeatHistory $repeats the repeats, or how to load them when their step comes
     * @param array<string, ImagePriorInput> $imageEstimates by puzzle id
     * @param array<string, PictureFactors> $pictures by puzzle id - the taste factor's
     * @param null|\Closure(string, float, float, TasteState): void $tasteStates every taste state after a window's first try (CandidateFitProgress::$tasteStates)
     */
    public function fit(
        CandidateEngine $candidate,
        PriorLookup $priors,
        RepeatHistory|\Closure $repeats,
        float $from,
        float $to,
        DateTimeImmutable $now,
        array $imageEstimates,
        PredictionModelParameters $shown,
        CandidateFeatures $features,
        UnboxedFirstTries $unboxed = new UnboxedFirstTries(),
        array $pictures = [],
        null|\Closure $tasteStates = null,
        bool $selectionLabels = false,
        null|\Closure $repeatShiftsSink = null,
    ): CandidateModelParameters {
        $progress = $this->begin($candidate, $priors, $from, $to, $shown, $features);
        $progress->pictures = $pictures;
        $progress->tasteStates = $tasteStates;
        $progress->selectionLabels = $selectionLabels;
        $progress->repeatShiftsSink = $repeatShiftsSink;
        $this->sample($progress, $candidate, $priors, $imageEstimates, $unboxed, $repeats instanceof RepeatHistory ? $repeats : $repeats());
        $this->fitNoise($progress, $candidate);
        $this->addEvidence($progress, $candidate);
        $this->adjustPace($progress, $candidate);
        $this->fitSizeCurve($progress, $candidate);

        return $this->finish($progress, $repeats, $now);
    }

    /**
     * Step 2, the brand prior's pseudo-count - what the candidate's brand priors rest on.
     */
    public function begin(CandidateEngine $candidate, PriorLookup $priors, float $from, float $to, PredictionModelParameters $shown, CandidateFeatures $features): CandidateFitProgress
    {
        $progress = new CandidateFitProgress(
            CandidateModelParameters::defaults()->with(features: $features->toArray(), thinSizes: $shown->thinSizes),
            $features,
            $from,
            $to,
        );

        if ($features->on('puzzle_weighted_brand')) {
            [$pseudo, $pseudoSamples] = $this->fitBrandPseudo($candidate->engine, $priors, $this->window($candidate->engine->set, $from, $to), $progress->parameters);
            $progress->parameters = $progress->parameters->with(brandPseudoPuzzles: $pseudo);
            $progress->add(['brand_pseudo_samples' => $pseudoSamples]);
        }

        $progress->lap('brand_pseudo');

        return $progress;
    }

    /**
     * The window's first tries as the shown model sees them - each sample's target, prior, size group, pace source and
     * spread - and the unboxed first tries' inputs: the last step that reads the shown model's as-of difficulty, the
     * priors and the image estimates (PredictionEngine::releaseAsOfDifficulty() after it).
     *
     * @param array<string, ImagePriorInput> $imageEstimates by puzzle id
     */
    public function sample(CandidateFitProgress $progress, CandidateEngine $candidate, PriorLookup $priors, array $imageEstimates, UnboxedFirstTries $unboxed, null|RepeatHistory $repeats = null): void
    {
        $engine = $candidate->engine;
        [$from, $to, $features] = [$progress->from, $progress->to, $progress->features];
        [$progress->samples, $progress->paceless] = $this->samples($candidate, $priors, $this->window($engine->set, $from, $to), $imageEstimates, $progress->parameters);

        // The size curve's own first tries (and v7's adjusted pace) read their puzzles' priors after the lookups are
        // released: two small maps
        if ($features->on('size_curve') || $features->on('adjusted_pace') || $progress->selectionLabels) {
            $priorsOf = self::priorsOf($priors, $imageEstimates, $progress->parameters);
            $set = $engine->set;

            foreach ($set->puzzles() as $puzzle) {
                $first = $set->attemptsOfPuzzle($puzzle)[0] ?? null;

                if ($first !== null) {
                    [$imageLog, $brandLog] = $priorsOf($puzzle, $set->pieces[$first]);

                    if ($imageLog !== null) {
                        $progress->fewImageLog[$puzzle] = $imageLog;
                    }

                    if ($brandLog !== null) {
                        $progress->fewBrandLog[$puzzle] = $brandLog;
                    }
                }
            }
        }

        if ($features->on('unboxed')) {
            for ($u = 0, $count = $unboxed->count(); $u < $count; $u++) {
                if ($unboxed->solved[$u] >= $from && $unboxed->solved[$u] < $to) {
                    $puzzle = $unboxed->puzzle[$u];
                    $progress->unboxed[] = [
                        $engine->inputsAt($unboxed->player[$u], $puzzle, $unboxed->pieces[$u], $unboxed->solved[$u], $unboxed->tracked[$u], $priors)
                            ->withImageEstimate($imageEstimates[$puzzle] ?? null),
                        $unboxed->seconds[$u],
                        $unboxed->competition[$u],
                        [$unboxed->player[$u], $puzzle, $unboxed->solved[$u], $unboxed->tracked[$u], $priors->puzzleWeightedBrandPrior($puzzle, $unboxed->pieces[$u], $progress->parameters->brandPseudoPuzzles), $unboxed->pieces[$u]],
                    ];
                }
            }
        }

        // v8's repeats (RepeatSkillModel): the window's repeats' first-try views, built like the unboxed first tries'
        // inputs - the shown part now, the candidate's evidence and pace by the later steps
        if ($repeats !== null) {
            $progress->repeats = $repeats;

            foreach ($repeats->solved as $r => $solved) {
                if ($solved < $from || $solved >= $to) {
                    continue;
                }

                [$player, $puzzle, $pieces, $tracked] = [$repeats->player[$r], $repeats->puzzle[$r], $repeats->pieces[$r], $repeats->tracked[$r]];
                $progress->repeatViews[] = [
                    $engine->inputsAt($player, $puzzle, $pieces, $solved, $tracked, $priors)->withImageEstimate($imageEstimates[$puzzle] ?? null),
                    $r,
                    [$player, $puzzle, $solved, $tracked, $priors->puzzleWeightedBrandPrior($puzzle, $pieces, $progress->parameters->brandPseudoPuzzles), $pieces],
                ];
            }
        }

        $progress->lap('samples');
    }

    /**
     * Step 1, the index noise - what the puzzles' evidence rests on.
     */
    public function fitNoise(CandidateFitProgress $progress, CandidateEngine $candidate): void
    {
        [$noise, $noiseSamples] = $this->fitIndexNoise($candidate, $progress->to, $progress->features->on('drift_index'));
        $progress->parameters = $progress->parameters->with(indexNoise: $noise);
        $progress->add(['noise_samples' => $noiseSamples]);
        $progress->lap('noise');
    }

    /**
     * Every window first try's evidence as of its moment (CandidateEngine::compute()) into the samples and the unboxed
     * first tries' inputs: after this nothing of the fit reads the attempt set or the engines.
     */
    public function addEvidence(CandidateFitProgress $progress, CandidateEngine $candidate): void
    {
        $samples = $progress->samples ?? throw new \LogicException('begin() first');
        $candidate->compute($progress->parameters, $progress->from);
        $samples->useEvidenceOf($candidate);

        foreach ($progress->unboxed as $u => [$inputs, , , [$player, $puzzle, $solved, $tracked, $prior]]) {
            $progress->unboxed[$u][0] = $inputs->withCandidate($candidate->evidenceAt($puzzle, $solved, $tracked, $progress->parameters), $prior, $candidate->experienceAt($player, $solved, $tracked));
        }

        $evidence = self::evidenceOfViews($candidate, $progress->repeatViews, $progress->parameters);

        foreach ($progress->repeatViews as $v => [$inputs, , [$player, , $solved, $tracked, $prior]]) {
            $progress->repeatViews[$v][0] = $inputs->withCandidate($evidence[$v] ?? CandidateEvidence::none(), $prior, $candidate->experienceAt($player, $solved, $tracked));
        }

        $progress->lap('evidence');
    }

    /**
     * v7, the difficulty-adjusted pace (switch adjusted_pace, AdjustedPace): an alternating fixed point - every puzzle's
     * candidate difficulty as known at the end of the window (each attempt's without its own index), every pair's
     * adjusted pace and drift from those, the indices once more against them - ADJUSTED_PACE_ITERATIONS times; then
     * every window first try's evidence (and the unboxed first tries') from the adjusted indices. With the switch off
     * and $selectionLabels (the evaluation) one pass for what the players pick, nothing applied.
     */
    public function adjustPace(CandidateFitProgress $progress, CandidateEngine $candidate): void
    {
        $features = $progress->features;
        $candidate->adjustedPace = null;
        $candidate->selection = null;
        $on = $features->on('adjusted_pace');

        if ($on === false && $progress->selectionLabels === false) {
            return;
        }

        $samples = $progress->samples ?? throw new \LogicException('begin() first');
        [$imageLogs, $brandLogs] = [$progress->fewImageLog, $progress->fewBrandLog];
        // The posterior with the prior variances fitted on the samples as they are (refitted later on the adjusted ones)
        [$parameters] = $this->fitPriorVariances($samples, $progress->parameters);
        $set = $candidate->engine->set;
        $driftAfter = $candidate->engine->driftAfter;
        $iterations = $on ? self::ADJUSTED_PACE_ITERATIONS : 1;
        $summary = [];

        for ($iteration = 1; $iteration <= $iterations; $iteration++) {
            $difficulty = self::difficultyWithoutOwnIndex($candidate, $progress->to, $parameters, $imageLogs, $brandLogs);
            $adjusted = AdjustedPace::compute($set, $difficulty, $driftAfter);
            unset($difficulty);

            if ($iteration === 1 && $progress->selectionLabels) {
                $candidate->selection = $adjusted;
            } elseif ($iteration === $iterations) {
                $adjusted->forgetSelection();
            }

            if ($on) {
                $previous = $candidate->adjustedPace;
                $candidate->adjustedPace = $adjusted;
                $summary = [...$summary, ...self::offsetSummary($adjusted, $previous, $iteration)];
            }
        }

        unset($driftAfter);

        if ($on === false) {
            $progress->lap('selection');

            return;
        }

        $progress->add(['adjusted_pace_iterations' => $iterations, ...$summary]);
        $progress->lap('adjusted_pace');

        // The window's evidence from the adjusted indices (addEvidence() once more), the size curve's own first tries'
        // difficulty with it
        $candidate->fewMoment = null;
        $candidate->fewDifficulty = [];
        $candidate->compute($progress->parameters, $progress->from);
        $samples->useEvidenceOf($candidate);

        foreach ($progress->unboxed as $u => [$inputs, , , [$player, $puzzle, $solved, $tracked, $prior]]) {
            $progress->unboxed[$u][0] = $inputs->withCandidate($candidate->evidenceAt($puzzle, $solved, $tracked, $progress->parameters), $prior, $candidate->experienceAt($player, $solved, $tracked));
        }

        $evidence = self::evidenceOfViews($candidate, $progress->repeatViews, $progress->parameters);

        foreach ($progress->repeatViews as $v => [$inputs, , [$player, , $solved, $tracked, $prior]]) {
            $progress->repeatViews[$v][0] = $inputs->withCandidate($evidence[$v] ?? CandidateEvidence::none(), $prior, $candidate->experienceAt($player, $solved, $tracked));
        }

        $progress->lap('adjusted_evidence');
    }

    /**
     * Every attempt's puzzle's candidate log difficulty as known at a moment - its indices known before it (with the
     * engine's current offsets) less the attempt's own index, and its prior (the image estimate, else the brand prior).
     *
     * @param array<string, float> $imageLogs
     * @param array<string, float> $brandLogs
     * @return SplFixedArray<null|float>
     */
    public static function difficultyWithoutOwnIndex(CandidateEngine $candidate, float $moment, CandidateModelParameters $parameters, array $imageLogs, array $brandLogs): SplFixedArray
    {
        $set = $candidate->engine->set;
        /** @var SplFixedArray<null|float> $difficulty */
        $difficulty = new SplFixedArray($set->count());

        foreach ($set->puzzles() as $puzzle) {
            $attempts = $set->attemptsOfPuzzle($puzzle);
            $terms = [];
            [$k, $weightSum, $weightedLogSum] = [0, 0.0, 0.0];

            foreach ($attempts as $i) {
                [$knownSolved, $knownTracked] = $set->knownFrom($i);

                if (($knownSolved <=> $moment ?: $knownTracked <=> $moment) >= 0) {
                    continue;
                }

                $term = $candidate->indexTerms($i, $parameters);

                if ($term !== null) {
                    $terms[$i] = $term;
                    $k++;
                    $weightSum += $term[2];
                    $weightedLogSum += $term[2] * $term[0];
                }
            }

            $imageLog = $imageLogs[$puzzle] ?? null;
            $brandLog = $brandLogs[$puzzle] ?? null;

            foreach ($attempts as $i) {
                $own = $terms[$i] ?? null;
                $evidence = $own !== null
                    ? new CandidateEvidence($k - 1, $weightSum - $own[2], $weightedLogSum - $own[2] * $own[0])
                    : new CandidateEvidence($k, $weightSum, $weightedLogSum);
                $difficulty[$i] = CandidatePredictionCalculator::puzzleLogDifficulty($evidence, $imageLog, $brandLog, $parameters);
            }
        }

        return $difficulty;
    }

    /**
     * @return array<string, int|float|string>
     */
    private static function offsetSummary(AdjustedPace $adjusted, null|AdjustedPace $previous, int $iteration): array
    {
        $offsets = [];
        $change = 0.0;

        foreach ($adjusted->rows() as [$i, $offset]) {
            $offsets[] = $offset;

            if ($previous !== null) {
                $change += abs($offset - ($previous->offsetAfter($i) ?? 0.0));
            }
        }

        if ($offsets === []) {
            return ['adjusted_pace_rows_' . $iteration => 0];
        }

        sort($offsets);
        $count = count($offsets);
        $mean = array_sum($offsets) / $count;
        $variance = 0.0;

        foreach ($offsets as $offset) {
            $variance += ($offset - $mean) ** 2;
        }

        return [
            'adjusted_pace_rows_' . $iteration => $count,
            'adjusted_pace_mean_' . $iteration => round($mean, 5),
            'adjusted_pace_sd_' . $iteration => round(sqrt($variance / $count), 5),
            'adjusted_pace_p10_' . $iteration => round(PredictionModelFitter::quantile($offsets, 0.1), 5),
            'adjusted_pace_p90_' . $iteration => round(PredictionModelFitter::quantile($offsets, 0.9), 5),
            'adjusted_pace_change_' . $iteration => $previous !== null ? round($change / $count, 6) : '-',
        ];
    }

    /**
     * The size curve (switch size_curve): the prior variances on the samples as they are, the curve on their posterior
     * difficulty (SizeCurveFitter), then every window first try paced once more - by the curve where it has a pace, else
     * as before (a first try without the shown model's pace joins, at the end, when the curve has one) - and the unboxed
     * first tries' curve inputs. Reads the attempt set and the drift states; the puzzles' priors from the maps sample()
     * kept - not the shown as-of difficulty, the prior lookup or the image estimates.
     */
    public function fitSizeCurve(CandidateFitProgress $progress, CandidateEngine $candidate): void
    {
        if ($progress->features->on('size_curve') === false) {
            $progress->paceless = [];
            $progress->fewImageLog = $progress->fewBrandLog = [];

            return;
        }

        $samples = $progress->samples ?? throw new \LogicException('begin() first');
        $parameters = $progress->parameters;
        [$imageLogs, $brandLogs] = [$progress->fewImageLog, $progress->fewBrandLog];
        $priorsOf = static fn (string $puzzle, int $pieces): array => [$imageLogs[$puzzle] ?? null, $brandLogs[$puzzle] ?? null];
        [$parameters, $varianceSummary] = $this->fitPriorVariances($samples, $parameters);
        $progress->add($varianceSummary);

        // The difficulty of the own first tries' puzzles as of the end of the window, once per puzzle
        $candidate->fewAsOf($progress->to);

        try {
            $curve = $this->sizeCurveFitter->fit($this->sizeCurveInputs($samples, $candidate, $priorsOf, $parameters), $samples->count());
        } catch (NotIdentifiable $e) {
            // Not identifiable from this window: the curve the candidate has (its last fit's), else the review's
            $kept = $progress->previousSizeCurve ?? new SizeCurve();
            $curve = new SizeCurve($kept->knots, $kept->values, $kept->beta, $kept->tau2, $kept->cPace, $kept->qCap, $kept->sigma1Squared, [
                'size_curve_not_identifiable' => $e->getMessage(),
                'size_curve_kept' => $progress->previousSizeCurve !== null ? 'previous' : 'default',
            ]);
        }

        $parameters = $parameters->with(sizeCurve: $curve);
        $progress->parameters = $parameters;
        $progress->add($curve->summary);
        $progress->lap('size_curve');

        $this->pace($samples, $progress->paceless, $candidate, $priorsOf, $parameters);
        $progress->paceless = [];
        $progress->fewImageLog = $progress->fewBrandLog = [];
        unset($samples);

        foreach ($progress->unboxed as $u => [$inputs, , , [$player, , $solved, $tracked, , $pieces]]) {
            $progress->unboxed[$u][0] = $inputs->withCandidatePace(
                $candidate->paceRowsAt($player, $solved, $tracked),
                $candidate->fewAt($player, $pieces, $solved, $tracked, self::logDifficultyAt($candidate, $solved, $tracked, $priorsOf, $parameters)),
            );
        }

        foreach ($progress->repeatViews as $v => [$inputs, , [$player, , $solved, $tracked, , $pieces]]) {
            $progress->repeatViews[$v][0] = $inputs->withCandidatePace(
                $candidate->paceRowsAt($player, $solved, $tracked),
                $candidate->fewAt($player, $pieces, $solved, $tracked, self::logDifficultyAt($candidate, $solved, $tracked, $priorsOf, $parameters)),
            );
        }

        $progress->lap('samples_with_curve');
    }

    /**
     * The samples paced by the fitted curve where it has a pace (in place - a second copy of the samples would be the
     * fit's peak), then the first tries without the shown model's pace that the curve paces, appended.
     *
     * @param list<array{0: int, 1: string, 2: float, 3: null|float, 4: int, 5: bool, 6: float}> $paceless [attempt, prior type, prior, median, first tries, at an event, the image estimate's variance]
     * @param \Closure(string, int): array{0: null|float, 1: null|float} $priorsOf
     */
    private function pace(CandidateSamples $samples, array $paceless, CandidateEngine $candidate, \Closure $priorsOf, CandidateModelParameters $parameters): void
    {
        $curve = $parameters->sizeCurve ?? throw new \LogicException('No size curve');
        $set = $candidate->engine->set;
        $pooledOf = static function (int $i) use ($curve, $set, $candidate, $priorsOf, $parameters): null|array {
            [$player, $pieces, $solved, $tracked] = [$set->player[$i], $set->pieces[$i], $set->solved[$i], $set->tracked[$i]];

            return $curve->pace(
                $pieces,
                $candidate->paceRowsAt($player, $solved, $tracked),
                $candidate->fewAt($player, $pieces, $solved, $tracked, self::logDifficultyAt($candidate, $solved, $tracked, $priorsOf, $parameters)),
            );
        };

        for ($s = 0, $count = $samples->count(); $s < $count; $s++) {
            $i = $samples->attempt($s);
            $pooled = $pooledOf($i);

            if ($pooled !== null) {
                $samples->repace($s, log($set->seconds[$i]) - $pooled[0], $pooled[2], $pooled[3], $pooled[1]);
            }
        }

        $added = [];

        foreach ($paceless as [$i, $priorType, $priorLog, $median, $firstTries, $competition, $estimateVariance]) {
            $pooled = $pooledOf($i);

            if ($pooled !== null) {
                $added[] = [$i, $priorType, $priorLog, $median, $firstTries, $competition, $pooled, $estimateVariance];
            }
        }

        $samples->grow(count($added));

        foreach ($added as [$i, $priorType, $priorLog, $median, $firstTries, $competition, $pooled, $estimateVariance]) {
            $samples->add(
                attempt: $i,
                target: log($set->seconds[$i]) - $pooled[0],
                priorType: $priorType,
                priorLog: $priorLog,
                group: PiecesGroup::fromPiecesCount($set->pieces[$i]),
                paceSource: $pooled[2],
                spread: $pooled[3],
                median: $median,
                firstTries: $firstTries,
                competition: $competition,
                pieces: $set->pieces[$i],
                paceVariance: $pooled[1],
                slot: $candidate->slotOf($i) ?? -1,
                player: $set->player[$i],
                puzzle: $set->puzzle[$i],
                solved: $set->solved[$i],
                tracked: $set->tracked[$i],
                estimateVariance: $estimateVariance,
            );
        }
    }

    /**
     * Steps 3-6 on what the earlier steps kept: the prior variances, the centre offsets, the first-try window, the
     * unboxed offset and scale, the repeats.
     *
     * @param RepeatHistory|\Closure(): RepeatHistory $repeats the repeats, or how to load them when their step comes
     */
    public function finish(CandidateFitProgress $progress, RepeatHistory|\Closure $repeats, DateTimeImmutable $now): CandidateModelParameters
    {
        $samples = $progress->samples ?? throw new \LogicException('begin() first');
        $features = $progress->features;
        $parameters = $progress->parameters;

        [$parameters, $varianceSummary] = $this->fitPriorVariances($samples, $parameters);
        $progress->add($varianceSummary);

        if ($features->on('centre_offsets')) {
            $parameters = $parameters->with(centreOffsets: $this->fitCentreOffsets($samples, $parameters));
        }

        $progress->lap('priors_offsets');
        [$parameters, $taste] = $this->fitTaste($progress, $samples, $parameters);
        $progress->lap('taste');
        $lookalikes = [];

        if ($features->on('picture_dispersion')) {
            foreach ($samples->puzzleInts() as $puzzleId => $puzzle) {
                $numbers = ($progress->pictures[$puzzleId] ?? null)?->lookalikes;

                if ($numbers !== null) {
                    $lookalikes[$puzzle] = $numbers;
                }
            }
        }

        [$parameters, $windowSummary] = $this->fitFirstTryWindow($samples, $parameters, $features, $taste, $lookalikes);
        unset($lookalikes);
        $progress->add($windowSummary);
        $progress->samples = null;
        unset($samples);
        $progress->lap('window');

        if ($features->on('unboxed')) {
            [$parameters, $unboxedSummary] = $this->fitUnboxed(array_map(static fn (array $unboxed): array => [$unboxed[0], $unboxed[1], $unboxed[2]], $progress->unboxed), $parameters);
            $progress->add($unboxedSummary);
            $progress->unboxed = [];
            $progress->lap('unboxed');
        }

        $history = $progress->repeats ?? ($repeats instanceof RepeatHistory ? $repeats : $repeats());
        [$parameters, $repeatSummary] = $this->fitRepeats($history, $progress->from, $progress->to, $parameters, $features->on('repeat_gap'));
        $progress->add($repeatSummary);
        $progress->lap('repeats');

        if ($progress->repeatViews !== []) {
            [$parameters, $skillSummary, $shifts] = $this->fitRepeatSkill($history, $progress->repeatViews, $parameters);
            $progress->add($skillSummary);
            $progress->repeatViews = [];
            $progress->lap('repeat_skill');

            // v9 (RepeatCorrectionModel): explicit terms on v8's residuals - only with v8's model and v9's inputs loaded
            if ($parameters->repeatSkill !== null && $history->hasVolumes()) {
                if ($progress->repeatShiftsSink !== null) {
                    ($progress->repeatShiftsSink)($shifts);
                }

                $parameters = $this->fitRepeatModels($progress, $history, $shifts, $parameters);
            }

            unset($shifts);
        }

        $progress->repeats = null;
        $progress->add(['memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576)]);

        return $parameters->with(fittedAt: $now, summary: $progress->summary);
    }

    /**
     * The repeats' models on v8's: v9's correction, v10's (README "Candidate v10": the same with the player's own terms,
     * stored next to v9's) and v11's refinement of v10's (README "Candidate v11"). Each is optional: one that fails, or
     * gives a number that cannot be stored (NAN / INF), is left out of this fit with a warning - the whole fit is one
     * transaction, so it would otherwise cost every model its daily refit. ShownPredictionModel::effective() then shows
     * the model before it until the next fit.
     *
     * @param array<int, float> $shifts v8's log shift of each window repeat
     */
    public function fitRepeatModels(CandidateFitProgress $progress, RepeatHistory $history, array $shifts, CandidateModelParameters $parameters): CandidateModelParameters
    {
        $steps = [
            'repeat_correction' => fn (CandidateModelParameters $parameters): array => $this->fitRepeatCorrection($history, $shifts, $parameters, $progress->features, $progress->to),
            'repeat_correction_v10' => fn (CandidateModelParameters $parameters): array => $this->fitRepeatCorrection($history, $shifts, $parameters, $progress->features, $progress->to, playerTerms: true),
            'repeat_refinement' => fn (CandidateModelParameters $parameters): array => $this->fitRepeatRefinement($history, $shifts, $parameters, $progress->features, $progress->to),
        ];

        foreach ($steps as $step => $fit) {
            try {
                [$fitted, $summary] = $fit($parameters);
                // What storing the fit does with it - throws on NAN and INF
                json_encode([$fitted->repeatCorrection?->toArray(), $fitted->repeatCorrectionV10?->toArray(), $fitted->repeatRefinement?->toArray(), $summary], JSON_THROW_ON_ERROR);
                $parameters = $fitted;
                $progress->add($summary);
            } catch (Throwable $e) {
                $this->logger->warning('A repeat model of the candidate prediction fit failed - this fit is stored without it', [
                    'model' => $step,
                    'exception' => $e,
                ]);
                $progress->add([$step . '_failed' => $e->getMessage()]);
            }

            $progress->lap($step);
        }

        return $parameters;
    }

    /**
     * Step 4b, the taste factor (switch taste): every sample's residual after the centre offsets, its player, puzzle,
     * picture and moment into TasteFitter; the model into the parameters, each sample's term and variance as of its
     * moment for the window's fit, every state after a first try to the progress's sink (stored), and the unboxed first
     * tries' inputs with the player's state as of them.
     *
     * @return array{0: CandidateModelParameters, 1: null|TasteFit}
     */
    private function fitTaste(CandidateFitProgress $progress, CandidateSamples $samples, CandidateModelParameters $parameters): array
    {
        $features = $progress->features;

        if ($features->on('taste') === false) {
            return [$parameters, null];
        }

        $pictures = [];
        $versions = [];

        foreach ($samples->puzzleInts() as $puzzleId => $puzzle) {
            $picture = $progress->pictures[$puzzleId] ?? null;

            if ($picture !== null) {
                $pictures[$puzzle] = $picture;

                if ($picture->version !== null) {
                    $versions[$picture->version] = ($versions[$picture->version] ?? 0) + 1;
                }
            }
        }

        // W is fitted on one basis: the version most pictures have (one at a time in practice)
        arsort($versions);
        $version = (string) (array_key_first($versions) ?? '');
        $rows = new TasteRows($samples->count(), $pictures);

        for ($s = 0, $count = $samples->count(); $s < $count; $s++) {
            $offset = $features->on('centre_offsets')
                ? $parameters->centreOffset(CandidatePredictionCalculator::offsetKeys($samples->group($s), $samples->paceSource($s)->value, WindowBucket::kBucket($samples->k($s)), $samples->priorType($s)))
                    + $parameters->experienceOffset($samples->firstTries($s))
                : 0.0;
            $logDifficulty = $this->logDifficulty($samples, $s, $parameters)[0];
            $residual = $samples->target($s) - $logDifficulty - $offset;
            $rows->add($samples->player($s), $samples->puzzle($s), $samples->pieces($s), $samples->solved($s), $samples->tracked($s), max(-self::RESIDUAL_CLIP, min(self::RESIDUAL_CLIP, $residual)), $samples->competition($s), $logDifficulty);
        }

        $playerIds = $samples->playerIds();
        $sink = $progress->tasteStates;
        $queries = [];

        foreach ($progress->unboxed as [, , , [$player, , $solved, $tracked]]) {
            $queries[] = [$samples->playerInt($player), $solved, $tracked];
        }

        $fit = $this->tasteFitter->fit(
            $rows,
            $version,
            $features->on('competition_player'),
            $sink !== null ? static function (int $player, float $solved, float $tracked, TasteState $state) use ($sink, $playerIds): void {
                $sink($playerIds[$player], $solved, $tracked, $state);
            } : null,
            $queries,
            $features->on('player_slope'),
        );
        $progress->add($fit->summary);

        if ($fit->model === null) {
            return [$parameters, null];
        }

        foreach ($progress->unboxed as $u => [$inputs, , , [, $puzzle]]) {
            $progress->unboxed[$u][0] = $inputs->withCandidateTaste($fit->queryStates[$u] ?? null, $progress->pictures[$puzzle] ?? null);
        }

        return [$parameters->with(taste: $fit->model), $fit];
    }

    /**
     * The window's attempts with a time.
     *
     * @return list<int>
     */
    private function window(FirstAttemptSet $set, float $from, float $to): array
    {
        $window = [];

        foreach ($set->solved as $i => $solved) {
            if ($solved >= $from && $solved < $to && $set->seconds[$i] > 0) {
                $window[] = $i;
            }
        }

        return $window;
    }

    /**
     * The inputs of the attempt's candidate prediction as of its moment: the shown model's inputs with the candidate's
     * evidence, its brand prior and (when it has one) the puzzle's image estimate.
     *
     * @param array<string, ImagePriorInput> $imageEstimates
     */
    public static function inputsFor(CandidateEngine $candidate, int $i, PriorLookup $priors, array $imageEstimates, CandidateModelParameters $parameters): StatisticalPredictionInputs
    {
        $set = $candidate->engine->set;
        $puzzle = $set->puzzle[$i];

        $inputs = $candidate->engine->inputsFor($i, $priors)
            ->withImageEstimate($imageEstimates[$puzzle] ?? null)
            ->withCandidate($candidate->evidenceFor($i), $priors->puzzleWeightedBrandPrior($puzzle, $set->pieces[$i], $parameters->brandPseudoPuzzles), $candidate->experienceOf($i));

        return self::withPaceInputs($inputs, $candidate, $set->player[$i], $set->pieces[$i], $set->solved[$i], $set->tracked[$i], $priors, $imageEstimates, $parameters);
    }

    /**
     * The size curve's inputs when the fit has a curve (else none - nothing reads them).
     *
     * @param array<string, ImagePriorInput> $imageEstimates
     */
    private static function withPaceInputs(StatisticalPredictionInputs $inputs, CandidateEngine $candidate, string $player, int $pieces, float $solved, float $tracked, PriorLookup $priors, array $imageEstimates, CandidateModelParameters $parameters): StatisticalPredictionInputs
    {
        if ($parameters->sizeCurve === null || $parameters->features()->on('size_curve') === false) {
            return $inputs;
        }

        return $inputs->withCandidatePace(
            $candidate->paceRowsAt($player, $solved, $tracked),
            $candidate->fewAt($player, $pieces, $solved, $tracked, self::logDifficultyAt($candidate, $solved, $tracked, self::priorsOf($priors, $imageEstimates, $parameters), $parameters)),
        );
    }

    /**
     * The inputs of an unboxed first try's candidate prediction as of its moment (it is not in the qualifying set).
     *
     * @param array<string, ImagePriorInput> $imageEstimates
     */
    public static function unboxedInputs(CandidateEngine $candidate, UnboxedFirstTries $unboxed, int $u, PriorLookup $priors, array $imageEstimates, CandidateModelParameters $parameters): StatisticalPredictionInputs
    {
        return self::inputsAt($candidate, $unboxed->player[$u], $unboxed->puzzle[$u], $unboxed->pieces[$u], $unboxed->solved[$u], $unboxed->tracked[$u], $priors, $imageEstimates, $parameters);
    }

    /**
     * The inputs of a candidate first-try prediction of any player × puzzle as of a moment (a solve outside the
     * qualifying set: the unboxed first tries, a repeat's first-try view): everything known strictly before it.
     *
     * @param array<string, ImagePriorInput> $imageEstimates
     */
    public static function inputsAt(CandidateEngine $candidate, string $player, string $puzzle, int $pieces, float $solved, float $tracked, PriorLookup $priors, array $imageEstimates, CandidateModelParameters $parameters): StatisticalPredictionInputs
    {
        $inputs = $candidate->engine->inputsAt($player, $puzzle, $pieces, $solved, $tracked, $priors)
            ->withImageEstimate($imageEstimates[$puzzle] ?? null)
            ->withCandidate(
                $candidate->evidenceAt($puzzle, $solved, $tracked, $parameters),
                $priors->puzzleWeightedBrandPrior($puzzle, $pieces, $parameters->brandPseudoPuzzles),
                $candidate->experienceAt($player, $solved, $tracked),
            );

        return self::withPaceInputs($inputs, $candidate, $player, $pieces, $solved, $tracked, $priors, $imageEstimates, $parameters);
    }

    /**
     * The unboxed offset (median residual against the boxed prediction, shrunk) and window: a scale of the fitted
     * variance (v4) or, switch unboxed_variance (v6), a variance of its own added to it - the unboxed noise does not grow
     * with the boxed window (v5 on the April split: 87.8 % of the k = 0 ones inside the 80 % window, 71.9 % at k = 20+).
     * The grid value whose hits of the unboxed predictions (the real path, with the offset) are closest to 50 / 80 %.
     * (Their taste terms from a W fitted without their player - the v5 TODO's suspicion for the April split's 75.6 % -
     * measured no different on either split: the same grid value; the drop is the unboxed first tries after the cut.)
     *
     * @param list<array{0: StatisticalPredictionInputs, 1: int, 2: bool}> $unboxed the window's, from begin() and addEvidence()
     * @return array{0: CandidateModelParameters, 1: array<string, int|float|string>}
     */
    private function fitUnboxed(array $unboxed, CandidateModelParameters $parameters): array
    {
        $residuals = [];
        $kept = [];

        foreach ($unboxed as [$inputs, $seconds, $competition]) {
            $boxed = $this->calculator->firstTry($inputs, $parameters, new SolveConditions(competition: $competition));

            if ($boxed === null) {
                continue;
            }

            $residuals[] = max(-self::RESIDUAL_CLIP, min(self::RESIDUAL_CLIP, log($seconds / $boxed->predictedSeconds)));
            $kept[] = [$inputs, $seconds, $competition];
        }

        $samples = count($residuals);

        if ($samples < self::MINIMUM_UNBOXED_SAMPLES) {
            return [$parameters, ['unboxed_samples' => $samples]];
        }

        $sorted = $residuals;
        sort($sorted);
        $offset = round(PredictionModelFitter::quantile($sorted, 0.5) * $samples / ($samples + self::UNBOXED_SHRINK), 5);
        $additive = $parameters->features()->on('unboxed_variance');
        $grid = $additive ? self::UNBOXED_VARIANCE_GRID : self::UNBOXED_SCALE_GRID;
        $best = null;

        foreach ($grid as $value) {
            [$scale, $variance] = $additive ? [1.0, $value] : [$value, 0.0];
            $hit50 = 0;
            $hit80 = 0;

            $trial = $parameters->with(unboxedOffset: $offset, contextScales: [...$parameters->contextScales, 'unboxed' => $scale], unboxedVariance: $variance);

            foreach ($kept as [$inputs, $seconds, $competition]) {
                $prediction = $this->calculator->firstTry(
                    $inputs,
                    $trial,
                    new SolveConditions(unboxed: true, competition: $competition),
                );

                if ($prediction === null) {
                    continue;
                }

                $hit50 += $seconds >= $prediction->rangeLowSeconds && $seconds <= $prediction->rangeHighSeconds ? 1 : 0;
                $hit80 += $seconds >= (int) $prediction->range80LowSeconds && $seconds <= (int) $prediction->range80HighSeconds ? 1 : 0;
            }

            $miss = abs($hit50 / $samples - 0.5) + abs($hit80 / $samples - 0.8);

            if ($best === null || $miss < $best[1] - 1e-9) {
                $best = [$value, $miss, $hit50 / $samples, $hit80 / $samples];
            }
        }

        [$scale, $variance] = $additive ? [1.0, $best[0]] : [$best[0], 0.0];

        return [
            $parameters->with(unboxedOffset: $offset, contextScales: [...$parameters->contextScales, 'unboxed' => $scale], unboxedVariance: $variance),
            ['unboxed_samples' => $samples, 'unboxed_offset' => $offset, 'unboxed_scale' => $scale, 'unboxed_variance' => $variance, 'unboxed_hit50' => round($best[2], 3), 'unboxed_hit80' => round($best[3], 3)],
        ];
    }

    public static function conditionsFor(CandidateEngine $candidate, int $i): SolveConditions
    {
        return new SolveConditions(competition: ($candidate->flags->of($i) & AttemptFlags::COMPETITION) !== 0);
    }

    /**
     * @return array{0: array<string, float>, 1: int}
     */
    private function fitIndexNoise(CandidateEngine $candidate, float $to, bool $driftAdjusted): array
    {
        $set = $candidate->engine->set;
        $normal = new NormalEquations(7);
        $samples = 0;
        $flatSum = 0.0;

        foreach ($set->puzzles() as $puzzle) {
            $rows = [];

            foreach ($set->attemptsOfPuzzle($puzzle) as $i) {
                if ($set->solved[$i] >= $to) {
                    break;
                }

                $inputs = $candidate->noiseInputs($i, $driftAdjusted);

                if ($inputs !== null) {
                    $rows[] = $inputs;
                }
            }

            $count = count($rows);

            if ($count < self::MINIMUM_NOISE_INDICES) {
                continue;
            }

            $sum = array_sum(array_column($rows, 0));

            foreach ($rows as [$log, $spread2, $inverseQ, $indirect, $flags]) {
                $deviation = min(abs($log - ($sum - $log) / ($count - 1)), self::NOISE_CLIP);
                $normal->add([
                    $spread2,
                    $inverseQ,
                    1.0,
                    $indirect ? 1.0 : 0.0,
                    ($flags & AttemptFlags::UNFLAGGED) !== 0 ? 1.0 : 0.0,
                    ($flags & AttemptFlags::AFTER_GROUP) !== 0 ? 1.0 : 0.0,
                    ($flags & AttemptFlags::COMMENTED) !== 0 ? 1.0 : 0.0,
                ], $deviation ** 2);
                $flatSum += $deviation ** 2;
                $samples++;
            }
        }

        if ($samples < self::MINIMUM_SAMPLES) {
            return [CandidateModelParameters::defaults()->indexNoise, $samples];
        }

        $coefficients = $normal->solveNonNegative();

        return [[
            'spread2' => round($coefficients[0], 6),
            'inv_q' => round($coefficients[1], 6),
            'constant' => round($coefficients[2], 6),
            'indirect' => round($coefficients[3], 6),
            'unflagged' => round($coefficients[4], 6),
            'after_group' => round($coefficients[5], 6),
            'commented' => round($coefficients[6], 6),
            'flat' => round($flatSum / $samples, 6),
        ], $samples];
    }

    /**
     * @param list<int> $window
     * @return array{0: float, 1: int}
     */
    private function fitBrandPseudo(PredictionEngine $engine, PriorLookup $priors, array $window, CandidateModelParameters $parameters): array
    {
        $samples = [];
        $set = $engine->set;

        foreach ($window as $i) {
            if ($engine->k[$i] !== 0) {
                continue;
            }

            $inputs = $engine->inputsFor($i, $priors);
            $baseline = TimePredictionCalculator::baselineFor($inputs, $parameters->paceParameters);

            if ($baseline === null || $baseline[0] <= 0) {
                continue;
            }

            $samples[] = [$i, log($set->seconds[$i] / $baseline[0]) - $baseline[1]];
        }

        $best = null;

        foreach (self::BRAND_PSEUDO_GRID as $pseudo) {
            $error = 0.0;
            $count = 0;

            foreach ($samples as [$i, $target]) {
                $prior = $priors->puzzleWeightedBrandPrior($set->puzzle[$i], $set->pieces[$i], $pseudo);

                if ($prior !== null) {
                    $error += abs($target - $prior);
                    $count++;
                }
            }

            if ($count >= self::MINIMUM_SAMPLES && ($best === null || $error / $count < $best[1])) {
                $best = [$pseudo, $error / $count];
            }
        }

        return [$best[0] ?? $parameters->brandPseudoPuzzles, count($samples)];
    }

    /**
     * Every first try of the window the candidate predicts, column by column: its target (ln seconds - ln pace - drift),
     * the prior and what the window keys need - its evidence is added by addEvidence(); and the first tries without a
     * pace of the shown rules, which the size curve may pace (fitSizeCurve()).
     *
     * @param list<int> $window
     * @param array<string, ImagePriorInput> $imageEstimates
     * @return array{0: CandidateSamples, 1: list<array{0: int, 1: string, 2: float, 3: null|float, 4: int, 5: bool, 6: float}>}
     */
    private function samples(CandidateEngine $candidate, PriorLookup $priors, array $window, array $imageEstimates, CandidateModelParameters $parameters): array
    {
        $features = $parameters->features();
        $samples = new CandidateSamples(count($window));
        $paceless = [];
        $engine = $candidate->engine;
        $set = $engine->set;

        foreach ($window as $i) {
            // The shown model's inputs with the candidate's brand prior - its evidence comes later (addEvidence())
            $puzzle = $set->puzzle[$i];
            $inputs = $engine->inputsFor($i, $priors)
                ->withImageEstimate($imageEstimates[$puzzle] ?? null)
                ->withCandidate(null, $priors->puzzleWeightedBrandPrior($puzzle, $set->pieces[$i], $parameters->brandPseudoPuzzles));
            $pace = CandidatePredictionCalculator::pace($inputs, $parameters);
            [$type, $prior] = $this->calculator->prior($inputs, $features->on('image_prior'), $features->on('puzzle_weighted_brand'));
            $score = $engine->score[$i] ?? null;
            $median = $engine->k[$i] >= TimePredictionCalculator::RATED_INDICES && $score !== null && $score > 0.0 ? log($score) : null;

            if ($pace === null) {
                // The size curve may pace it from the player's other sizes (fitSizeCurve())
                if ($features->on('size_curve')) {
                    $paceless[] = [$i, $type, $prior ?? 0.0, $median, $candidate->experienceOf($i), ($candidate->flags->of($i) & AttemptFlags::COMPETITION) !== 0, ($imageEstimates[$puzzle] ?? null)?->variance() ?? 0.0];
                }

                continue;
            }

            $samples->add(
                attempt: $i,
                target: log($set->seconds[$i]) - $pace[0],
                priorType: $type,
                priorLog: $prior ?? 0.0,
                group: PiecesGroup::fromPiecesCount($inputs->piecesCount),
                paceSource: $pace[3],
                spread: $pace[2],
                median: $median,
                firstTries: $candidate->experienceOf($i),
                competition: ($candidate->flags->of($i) & AttemptFlags::COMPETITION) !== 0,
                pieces: $set->pieces[$i],
                paceVariance: $pace[1],
                player: $set->player[$i],
                puzzle: $puzzle,
                solved: $set->solved[$i],
                tracked: $set->tracked[$i],
                estimateVariance: ($imageEstimates[$puzzle] ?? null)?->variance() ?? 0.0,
            );
        }

        $samples->finish();

        return [$samples, $paceless];
    }

    /**
     * A variance per prior type (or one for all, switch prior_types): the grid value whose posterior means come
     * closest to the first tries at puzzles with 0-PRIOR_MAX_K indices. With image_interval (v6) an image estimate's
     * variance is the type's × (its own variance ÷ the window's median one)^IMAGE_INTERVAL_EXPONENT, the grid over the
     * type's - measured on both time splits: the exponent the window picks (0.75-1) made 1500+ pieces worse on one,
     * 0.5 improved every group on both (README "Candidate v6").
     *
     * @return array{0: CandidateModelParameters, 1: array<string, int|float|string>}
     */
    private function fitPriorVariances(CandidateSamples $samples, CandidateModelParameters $parameters): array
    {
        $perType = $parameters->features()->on('prior_types');
        $byType = [];

        for ($s = 0, $count = $samples->count(); $s < $count; $s++) {
            if ($samples->k($s) > self::PRIOR_MAX_K) {
                continue;
            }

            $byType[$perType ? $samples->priorType($s) : 'pooled'][] = $s;
        }

        $interval = $perType && $parameters->features()->on('image_interval');
        $reference = 0.0;

        if ($interval && isset($byType[ImageEstimatePrior::NAME])) {
            $estimateVariances = array_values(array_filter(array_map($samples->estimateVariance(...), $byType[ImageEstimatePrior::NAME]), static fn (float $variance): bool => $variance > 0.0));
            $reference = $estimateVariances !== [] ? self::median($estimateVariances) : 0.0;
        }

        $parameters = $interval && $reference > 0.0
            ? $parameters->with(imageIntervalExponent: self::IMAGE_INTERVAL_EXPONENT, imageIntervalReference: round($reference, 8))
            : $parameters->with(imageIntervalExponent: 0.0, imageIntervalReference: 0.0);
        $variances = [];
        $summary = $interval ? ['image_interval_reference' => round($reference, 6)] : [];

        foreach ($byType as $type => $members) {
            $summary['prior_samples_' . $type] = count($members);

            if (count($members) < self::MINIMUM_SAMPLES) {
                continue;
            }

            $best = null;

            foreach (self::PRIOR_VARIANCE_GRID as $variance) {
                $trial = $parameters->with(priorVariances: [...$parameters->priorVariances, $type => $variance]);
                $error = 0.0;

                foreach ($members as $s) {
                    $error += abs($samples->target($s) - $samples->evidence($s)->posterior($samples->priorLog($s), self::samplePriorVariance($samples, $s, $trial))[0]);
                }

                if ($best === null || $error < $best[1]) {
                    $best = [$variance, $error];
                }
            }

            $variances[$type] = $best[0];
            $summary['prior_variance_' . $type] = $best[0];
            $summary['prior_mae_' . $type] = round($best[1] / count($members), 4);
        }

        return [$parameters->with(priorVariances: [...$parameters->priorVariances, ...$variances]), $summary];
    }

    /**
     * The prior variance of a sample (its type's, an image estimate's from its own interval - v6).
     */
    private static function samplePriorVariance(CandidateSamples $samples, int $s, CandidateModelParameters $parameters): float
    {
        $estimateVariance = $samples->estimateVariance($s);

        return CandidatePredictionCalculator::priorVarianceOf($parameters, $samples->priorType($s), $estimateVariance > 0.0 ? $estimateVariance : null);
    }

    /**
     * The median residual per key, less the window's overall median (a level the whole window shares is a period
     * effect - measured: it did not carry over to the next months, the structure did), shrunk; then the same for the
     * player's experience on what the keys leave.
     *
     * @return array<string, float>
     */
    private function fitCentreOffsets(CandidateSamples $samples, CandidateModelParameters $parameters): array
    {
        $residuals = [];

        for ($s = 0, $count = $samples->count(); $s < $count; $s++) {
            $residuals[$s] = max(-self::RESIDUAL_CLIP, min(self::RESIDUAL_CLIP, $samples->target($s) - $this->logDifficulty($samples, $s, $parameters)[0]));
        }

        if ($residuals === []) {
            return [];
        }

        $level = self::median($residuals);
        $offsets = [];
        $keysOf = static fn (int $s): array => CandidatePredictionCalculator::offsetKeys($samples->group($s), $samples->paceSource($s)->value, WindowBucket::kBucket($samples->k($s)), $samples->priorType($s));

        foreach (self::perLevel(count($residuals), $keysOf, static fn (int $s): float => $residuals[$s]) as $byKey) {
            $offsets = [...$offsets, ...self::shrunkMedians($byKey, $level)];
        }

        $withOffsets = $parameters->with(centreOffsets: $offsets);
        $byExperience = [];

        foreach ($residuals as $s => $residual) {
            $bucket = CandidateModelParameters::experienceBucket($samples->firstTries($s));

            if ($bucket !== null) {
                $keys = CandidatePredictionCalculator::offsetKeys($samples->group($s), $samples->paceSource($s)->value, WindowBucket::kBucket($samples->k($s)), $samples->priorType($s));
                $byExperience['experience|' . $bucket][] = $residual - $withOffsets->centreOffset($keys);
            }
        }

        return [...$offsets, ...self::shrunkMedians($byExperience, $level)];
    }

    /**
     * The samples' values per key, one key level (its number of "|") at a time - every key of a sample is a fallback
     * level, so collecting all of them at once held the whole sample several times over (the fit runs in 512 MB).
     *
     * @param callable(int): list<string> $keysOf
     * @param callable(int): float $valueOf
     * @return iterable<array<string, list<float>>>
     */
    private static function perLevel(int $count, callable $keysOf, callable $valueOf): iterable
    {
        for ($level = 0; $level <= 4; $level++) {
            $byKey = [];

            for ($s = 0; $s < $count; $s++) {
                foreach ($keysOf($s) as $key) {
                    if (substr_count($key, '|') === $level) {
                        $byKey[$key][] = $valueOf($s);
                    }
                }
            }

            yield $byKey;
        }
    }

    /**
     * @param array<string, list<float>> $byKey
     * @return array<string, float>
     */
    private static function shrunkMedians(array $byKey, float $level): array
    {
        $offsets = [];
        ksort($byKey);

        foreach ($byKey as $key => $values) {
            $count = count($values);

            if ($count >= self::MINIMUM_KEY_SAMPLES) {
                $offsets[$key] = round((self::median($values) - $level) * $count / ($count + self::OFFSET_SHRINK), 5);
            }
        }

        return $offsets;
    }

    /**
     * @param array<int, float> $values
     */
    private static function median(array $values): float
    {
        sort($values);

        return PredictionModelFitter::quantile($values, 0.5);
    }

    /**
     * @param array<int, PictureLookalikes> $lookalikes by the samples' puzzle int - the picture term's (v6)
     * @return array{0: CandidateModelParameters, 1: array<string, int|float|string>}
     */
    private function fitFirstTryWindow(CandidateSamples $samples, CandidateModelParameters $parameters, CandidateFeatures $features, null|TasteFit $taste = null, array $lookalikes = []): array
    {
        $tasteTerms = $taste?->terms;
        $tasteVariances = $taste?->variances;
        $count = $samples->count();

        if ($count < self::MINIMUM_SAMPLES) {
            return [$parameters, ['window_samples' => $count]];
        }

        $errors = [];
        $posteriorVariances = [];
        $dispersions = [];

        for ($s = 0, $count = $samples->count(); $s < $count; $s++) {
            [$logDifficulty, $posteriorVariance] = $this->logDifficulty($samples, $s, $parameters);
            $offset = $features->on('centre_offsets')
                ? $parameters->centreOffset(CandidatePredictionCalculator::offsetKeys($samples->group($s), $samples->paceSource($s)->value, WindowBucket::kBucket($samples->k($s)), $samples->priorType($s)))
                    + $parameters->experienceOffset($samples->firstTries($s))
                : 0.0;
            $errors[$s] = $samples->target($s) - $logDifficulty - $offset - ($tasteTerms !== null ? (float) $tasteTerms[$s] : 0.0);
            $posteriorVariances[$s] = $posteriorVariance;
            $dispersions[$s] = $features->on('dispersion') ? $samples->evidence($s)->dispersion($parameters->dispersionShrink) : 0.0;
        }

        $perGroup = [];

        for ($s = 0; $s < $count; $s++) {
            $group = $samples->group($s);
            $perGroup[$group->value] = ($perGroup[$group->value] ?? 0) + 1;
        }
        $groups = array_values(array_filter(PiecesGroup::cases(), static fn (PiecesGroup $group): bool => ($perGroup[$group->value] ?? 0) >= self::MINIMUM_SIZE_TERM_SAMPLES));
        $curve = $parameters->sizeCurve !== null && $features->on('size_curve');
        $paceSources = $features->on('pace_terms') ? [PaceSource::Interpolated, PaceSource::Scaled500] : [];

        if ($curve) {
            $paceSources = [...$paceSources, PaceSource::Pooled, PaceSource::PooledFew, PaceSource::PooledOwn];
        }

        // New players scatter more (their pace rests on few first tries) - a term of their own, with the offsets
        $experiences = $features->on('centre_offsets') ? ['lt10', 'lt30'] : [];
        $columns = 2 + count($groups) + count($paceSources) + count($experiences) + ($features->on('dispersion') ? 1 : 0) + ($curve ? 1 : 0) + ($tasteVariances !== null ? 1 : 0);
        $tasteVarianceOf = static fn (int $s): float => $tasteVariances !== null ? (float) $tasteVariances[$s] : 0.0;
        $rowOf = static function (int $s) use ($samples, $posteriorVariances, $groups, $paceSources, $experiences, $features, $dispersions, $curve, $tasteVariances, $tasteVarianceOf): array {
            $row = [$samples->spread($s) ** 2, $posteriorVariances[$s]];

            foreach ($groups as $group) {
                $row[] = $samples->group($s) === $group ? 1.0 : 0.0;
            }

            foreach ($paceSources as $paceSource) {
                $row[] = $samples->paceSource($s) === $paceSource ? 1.0 : 0.0;
            }

            foreach ($experiences as $experience) {
                $row[] = CandidateModelParameters::experienceBucket($samples->firstTries($s)) === $experience ? 1.0 : 0.0;
            }

            if ($features->on('dispersion')) {
                $row[] = $dispersions[$s];
            }

            if ($curve) {
                $row[] = $samples->paceVariance($s);
            }

            if ($tasteVariances !== null) {
                $row[] = $tasteVarianceOf($s);
            }

            return $row;
        };
        $normal = new NormalEquations($columns);

        foreach ($errors as $s => $error) {
            $normal->add($rowOf($s), min(abs($error), self::RESIDUAL_CLIP) ** 2);
        }

        $coefficients = $normal->solveNonNegative();
        unset($normal);

        // v6 (switch picture_dispersion): the k = 0 picture term - fitted on what the other terms leave, then its weight
        // with them (fitPictureDispersion())
        $pictureTerms = [];
        $pictureModel = null;

        if ($features->on('picture_dispersion') && $lookalikes !== []) {
            $pictureModel = $this->fitPictureDispersion($samples, $errors, $lookalikes, static function (int $s) use ($rowOf, $coefficients): float {
                $variance = 0.0;

                foreach ($rowOf($s) as $column => $value) {
                    $variance += $coefficients[$column] * $value;
                }

                return $variance;
            });

            if ($pictureModel !== null) {
                $normal = new NormalEquations($columns + 1);

                foreach ($errors as $s => $error) {
                    $pictureTerms[$s] = $samples->k($s) === 0 ? $pictureModel->relative($lookalikes[$samples->puzzle($s)] ?? null) : 0.0;
                    $normal->add([...$rowOf($s), $pictureTerms[$s]], min(abs($error), self::RESIDUAL_CLIP) ** 2);
                }

                $coefficients = $normal->solveNonNegative();
                unset($normal);
                $pictureModel = $pictureModel->with(round($coefficients[$columns], 6));

                foreach ($pictureTerms as $s => $relative) {
                    $pictureTerms[$s] = $pictureModel->weight * $relative;
                }
            }
        }

        $pictureTermOf = static fn (int $s): float => $pictureTerms[$s] ?? 0.0;
        $sizeTerms = $parameters->sizeTerms;
        $column = 2;

        foreach ($groups as $group) {
            $sizeTerms[$group->value] = round($coefficients[$column++], 6);
        }

        $paceTerms = [];

        foreach ($paceSources as $paceSource) {
            $paceTerms[$paceSource->value] = round($coefficients[$column++], 6);
        }

        foreach ($experiences as $experience) {
            $paceTerms['experience|' . $experience] = round($coefficients[$column++], 6);
        }

        $spreads = $samples->spreads();
        $parameters = $parameters->with(
            spreadWeight: round($coefficients[0], 6),
            posteriorWeight: round($coefficients[1], 6),
            sizeTerms: $sizeTerms,
            paceTerms: $paceTerms,
            dispersionWeight: $features->on('dispersion') ? round($coefficients[$column], 6) : 0.0,
            consistencyEdges: PredictionModelFitter::quartileEdges($spreads),
            paceVarianceWeight: $curve ? round($coefficients[$columns - 1 - ($tasteVariances !== null ? 1 : 0)], 6) : 0.0,
            tasteVarianceWeight: $tasteVariances !== null ? round($coefficients[$columns - 1], 6) : 0.0,
            pictureDispersion: $pictureModel,
        );

        $summary = ['window_samples' => $count, ...($pictureModel !== null ? ['picture_dispersion_weight' => $pictureModel->weight, ...$pictureModel->summary] : [])];

        // The competition scale: how much of the fitted variance an event's first tries use
        if ($features->on('competition')) {
            $ratio = [0.0, 0.0, 0];

            foreach ($errors as $s => $error) {
                if ($samples->competition($s)) {
                    $ratio[0] += min(abs($error), self::RESIDUAL_CLIP) ** 2;
                    $ratio[1] += $parameters->firstTrySigma($samples->spread($s), $posteriorVariances[$s], $samples->group($s), $samples->paceSource($s), $dispersions[$s], 1.0, $samples->firstTries($s), $samples->paceVariance($s), $tasteVarianceOf($s), $pictureTermOf($s)) ** 2;
                    $ratio[2]++;
                }
            }

            $summary['competition_samples'] = $ratio[2];

            if ($ratio[2] >= self::MINIMUM_KEY_SAMPLES && $ratio[1] > 0.0) {
                $parameters = $parameters->with(contextScales: [...$parameters->contextScales, 'competition' => round($ratio[0] / $ratio[1], 4)]);
            }
        }

        $standardised = [];

        foreach ($errors as $s => $error) {
            $competition = $features->on('competition') && $samples->competition($s);
            $standardised[$s] = $error / $parameters->firstTrySigma($samples->spread($s), $posteriorVariances[$s], $samples->group($s), $samples->paceSource($s), $dispersions[$s], $parameters->contextScale($competition, false), $features->on('centre_offsets') ? $samples->firstTries($s) : null, $samples->paceVariance($s), $tasteVarianceOf($s), $pictureTermOf($s));
        }

        unset($errors, $posteriorVariances, $dispersions, $pictureTerms);
        $keysOf = static fn (int $s): array => CandidatePredictionCalculator::firstTryKeys(
            WindowBucket::quartile($samples->spread($s), $parameters->consistencyEdges),
            WindowBucket::kBucket($samples->k($s)),
            $samples->group($s),
            $features->on('source_quantiles') ? $samples->priorType($s) : null,
            CandidatePredictionCalculator::paceKey($samples->paceSource($s), $samples->pieces($s)),
        );
        $quantiles = $parameters->quantiles;

        foreach (self::perLevel($count, $keysOf, static fn (int $s): float => $standardised[$s]) as $byKey) {
            $quantiles = [...$quantiles, ...self::quantileTable($byKey)];
        }

        return [$parameters->with(quantiles: $quantiles), $summary];
    }

    /**
     * The k = 0 picture term (v6, data-mining F8): a ridge regression of what the window's other terms leave of the
     * squared error (clipped, less their fitted variance) on the standardised look-alike numbers, over first tries at
     * puzzles with 0-PRIOR_MAX_K indices - the numbers say where players will disagree before anybody solved the puzzle;
     * centred on the median puzzle of the window. Measured on the review's dumps (both splits): the k = 0 window's 80 %
     * interval score -1.4 % (June) / -1.3 % (April), the fifth of puzzles it widens most 44.6 / 75.2 -> 47.3 / 78.5 % hits.
     * Null with too few first tries.
     *
     * @param array<int, float> $errors by sample
     * @param array<int, PictureLookalikes> $lookalikes by puzzle int
     * @param \Closure(int): float $fitted the other terms' variance of a sample
     */
    private function fitPictureDispersion(CandidateSamples $samples, array $errors, array $lookalikes, \Closure $fitted): null|PictureDispersionModel
    {
        $rows = [];
        $targets = [];

        foreach ($errors as $s => $error) {
            $numbers = $lookalikes[$samples->puzzle($s)] ?? null;

            if ($numbers === null || $samples->k($s) > self::PRIOR_MAX_K) {
                continue;
            }

            $rows[] = $numbers->values;
            $targets[] = min(abs($error), self::RESIDUAL_CLIP) ** 2 - $fitted($s);
        }

        if (count($rows) < self::MINIMUM_SAMPLES) {
            return null;
        }

        return PictureDispersionModel::fit($rows, $targets, array_values($lookalikes), self::PICTURE_DISPERSION_RIDGE);
    }

    /**
     * @return array{0: CandidateModelParameters, 1: array<string, int|float|string>}
     */
    private function fitRepeats(RepeatHistory $repeats, float $from, float $to, CandidateModelParameters $parameters, bool $withGap): array
    {
        $window = [];

        foreach ($repeats->solved as $i => $solved) {
            if ($solved >= $from && $solved < $to) {
                $window[] = $i;
            }
        }

        if (count($window) < self::MINIMUM_SAMPLES) {
            return [$parameters, ['repeat_samples' => count($window)]];
        }

        $gaps = $withGap ? ['1_3m', '3_12m', 'gt12m'] : [];
        $gapOf = static fn (int $i): string => $withGap ? TimePredictionCalculator::classifyGap($repeats->gapDays[$i]) : 'any';

        // The gap's offset first (median residual, shrunk), then the variance around the shifted centre
        $offsets = [];

        if ($withGap) {
            $byGap = [];

            foreach ($window as $i) {
                $byGap[$gapOf($i)][] = max(-self::RESIDUAL_CLIP, min(self::RESIDUAL_CLIP, log($repeats->seconds[$i] / $repeats->predicted[$i])));
            }

            foreach ($byGap as $gap => $residuals) {
                $count = count($residuals);

                if ($count >= self::MINIMUM_KEY_SAMPLES) {
                    sort($residuals);
                    $offsets[$gap] = round(PredictionModelFitter::quantile($residuals, 0.5) * $count / ($count + self::OFFSET_SHRINK), 5);
                }
            }
        }

        $normal = new NormalEquations(2 + count($gaps));
        $errors = [];

        foreach ($window as $i) {
            $gap = $gapOf($i);
            $error = log($repeats->seconds[$i] / ($repeats->predicted[$i] * exp($offsets[$gap] ?? 0.0)));
            $errors[$i] = $error;
            $row = [$repeats->spread[$i] ** 2, 1.0];

            foreach ($gaps as $candidateGap) {
                $row[] = $gap === $candidateGap ? 1.0 : 0.0;
            }

            $normal->add($row, min(abs($error), self::RESIDUAL_CLIP) ** 2);
        }

        $coefficients = $normal->solveNonNegative();
        $gapTerms = [];

        foreach ($gaps as $index => $gap) {
            $gapTerms[$gap] = round($coefficients[2 + $index], 6);
        }

        $parameters = $parameters->with(
            repeatSpreadWeight: round($coefficients[0], 6),
            repeatConstant: round($coefficients[1], 6),
            repeatGapTerms: $gapTerms,
            repeatGapOffsets: $offsets,
            repeatConsistencyEdges: PredictionModelFitter::quartileEdges(array_map(static fn (int $i): float => $repeats->spread[$i], $window)),
        );

        $byKey = [];

        foreach ($errors as $i => $error) {
            $gap = $gapOf($i);
            $z = $error / $parameters->repeatSigma($repeats->spread[$i], $gap);

            foreach (CandidatePredictionCalculator::repeatKeys(WindowBucket::quartile($repeats->spread[$i], $parameters->repeatConsistencyEdges), $repeats->group[$i], $gap) as $key) {
                $byKey[$key][] = $z;
            }
        }

        return [$parameters->with(quantiles: [...$parameters->quantiles, ...self::quantileTable($byKey)]), ['repeat_samples' => count($window)]];
    }

    /**
     * The candidate's evidence of each repeat view's puzzle as of the repeat - CandidateEngine::evidenceAt() for every
     * view, but one pass per puzzle: its indices in the order they became known, the views in time order, a running
     * sum (the evidence is a sum of terms). evidenceAt() per view would read every index of a popular puzzle once per
     * repeat of it.
     *
     * @param list<array{0: StatisticalPredictionInputs, 1: int, 2: array{0: string, 1: string, 2: float, 3: float, 4: null|float, 5: int}}> $views
     * @return array<int, CandidateEvidence> by the view's position
     */
    private static function evidenceOfViews(CandidateEngine $candidate, array $views, CandidateModelParameters $parameters): array
    {
        $byPuzzle = [];

        foreach ($views as $v => [, , [, $puzzle, $solved, $tracked]]) {
            $byPuzzle[$puzzle][] = [$solved, $tracked, $v];
        }

        $evidence = [];
        $set = $candidate->engine->set;

        foreach ($byPuzzle as $puzzle => $moments) {
            $terms = [];

            foreach ($set->attemptsOfPuzzle((string) $puzzle) as $i) {
                $term = $candidate->indexTerms($i, $parameters);

                if ($term !== null) {
                    [$knownSolved, $knownTracked] = $set->knownFrom($i);
                    $terms[] = [$knownSolved, $knownTracked, $term];
                }
            }

            usort($terms, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            usort($moments, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $sum = CandidateEvidence::none();
            [$next, $count] = [0, count($terms)];

            foreach ($moments as [$solved, $tracked, $v]) {
                // An index known strictly before the repeat counts (evidenceAt()'s rule)
                while ($next < $count && ($terms[$next][0] <=> $solved ?: $terms[$next][1] <=> $tracked) < 0) {
                    $sum = $sum->with($terms[$next][2][0], $terms[$next][2][1], $terms[$next][2][2]);
                    $next++;
                }

                $evidence[$v] = $sum;
            }
        }

        return $evidence;
    }

    /**
     * v8's repeat (RepeatSkillModel): per attempt group a Huber regression of the window's clipped repeat residuals
     * (against the statistical centre) on [1, g, d, d × g] - g = ln(1 + gap ÷ 30 days), d = the clipped log difference of
     * the first-try view and the centre - then the window around the moved centre: σ² by non-negative least squares on
     * [spread², 1, a gap term per bucket], the standardised errors' quantiles by consistency × size group × gap. A repeat
     * without a first-try view keeps v7's repeat and is in neither fit.
     *
     * @param list<array{0: StatisticalPredictionInputs, 1: int, 2: array{0: string, 1: string, 2: float, 3: float, 4: null|float, 5: int}}> $views
     * @return array{0: CandidateModelParameters, 1: array<string, int|float|string>, 2: array<int, float>} [parameters, summary, v8's log shift of each repeat it moved by the RepeatHistory row - v9's fit reads them]
     */
    private function fitRepeatSkill(RepeatHistory $repeats, array $views, CandidateModelParameters $parameters): array
    {
        $rows = [];

        foreach ($views as [$inputs, $r]) {
            $firstTry = $this->calculator->firstTryView($inputs, $parameters);

            if ($firstTry === null || $firstTry->predictedSeconds <= 0) {
                continue;
            }

            $rows[] = [$r, RepeatSkillModel::difference(log($firstTry->predictedSeconds), log($repeats->predicted[$r]))];
        }

        $summary = ['repeat_skill_samples' => count($rows), 'repeat_skill_without_view' => count($views) - count($rows)];
        $coefficients = [];

        foreach ([RepeatSkillModel::FIRST, RepeatSkillModel::LATER] as $group) {
            $design = [];
            $targets = [];

            foreach ($rows as [$r, $difference]) {
                if (RepeatSkillModel::attemptGroup($repeats->previousSolves[$r]) !== $group) {
                    continue;
                }

                $g = RepeatSkillModel::gapFeature($repeats->gapDays[$r]);
                $design[] = [1.0, $g, $difference, $difference * $g];
                $targets[] = max(-self::RESIDUAL_CLIP, min(self::RESIDUAL_CLIP, log($repeats->seconds[$r] / $repeats->predicted[$r])));
            }

            $summary['repeat_skill_samples_' . $group] = count($targets);

            if (count($targets) < self::MINIMUM_SAMPLES) {
                continue;
            }

            $beta = self::huber($design, $targets);
            $coefficients[$group] = [round($beta[0], 6), round($beta[1], 6), round($beta[2], 6), round($beta[3], 6)];
        }

        if ($coefficients === []) {
            return [$parameters, $summary, []];
        }

        $model = new RepeatSkillModel($coefficients, 0.0, 0.0, [], $parameters->repeatConsistencyEdges, []);
        $shifts = [];
        $gaps = array_slice(RepeatSkillModel::GAP_BUCKETS, 1);
        $normal = new NormalEquations(2 + count($gaps));
        $errors = [];

        foreach ($rows as [$r, $difference]) {
            $shift = $model->shift($difference, $repeats->gapDays[$r], $repeats->previousSolves[$r]);

            if ($shift === null) {
                continue;
            }

            $shifts[$r] = $shift;
            $gap = RepeatSkillModel::gapBucket($repeats->gapDays[$r]);
            $error = log($repeats->seconds[$r] / ($repeats->predicted[$r] * exp($shift)));
            $errors[$r] = $error;
            $row = [$repeats->spread[$r] ** 2, 1.0];

            foreach ($gaps as $candidateGap) {
                $row[] = $gap === $candidateGap ? 1.0 : 0.0;
            }

            $normal->add($row, min(abs($error), self::RESIDUAL_CLIP) ** 2);
        }

        $solution = $normal->solveNonNegative();
        $gapTerms = [];

        foreach ($gaps as $index => $gap) {
            $gapTerms[$gap] = round($solution[2 + $index], 6);
        }

        $edges = PredictionModelFitter::quartileEdges(array_map(static fn (int $r): float => $repeats->spread[$r], array_keys($errors)));
        $model = $model->withWindow(round($solution[0], 6), round($solution[1], 6), $gapTerms, $edges, [], []);
        $byKey = [];

        foreach ($errors as $r => $error) {
            $gap = RepeatSkillModel::gapBucket($repeats->gapDays[$r]);
            $z = $error / $model->sigma($repeats->spread[$r], $gap);

            foreach (RepeatSkillModel::keys(WindowBucket::quartile($repeats->spread[$r], $edges), $repeats->group[$r], $gap) as $key) {
                $byKey[$key][] = $z;
            }
        }

        foreach ($coefficients as $group => [$c0, $c1, $b0, $b1]) {
            $summary['repeat_skill_' . $group] = sprintf('%.4f %.4f %.4f %.4f', $c0, $c1, $b0, $b1);
        }

        $model = $model->withWindow($model->spreadWeight, $model->constant, $gapTerms, $edges, self::quantileTable($byKey), $summary);

        return [$parameters->with(repeatSkill: $model), $summary, $shifts];
    }

    /**
     * v9's repeat correction (RepeatCorrectionModel, README "Candidate v9"): on the residuals of v8's centre (the window's
     * repeats v8 moved - $shifts), a Huber fit (δ 0.15, the residuals clipped like v8's) of the continuous terms
     * [1, ln(1 + earlier solves of the puzzle), ln(1 + days since the last), ln(1 + earlier solo solves), ln(1 + earlier
     * pair / team results)] - each behind its switch - weighted by recency (2^(-age ÷ RECENCY_HALF_LIFE_DAYS) before the
     * window's end, switch v9_recency; else flat), backfitted CORRECTION_BACKFIT_ROUNDS times with two offset sets shrunk
     * toward 0 (Σ w r ÷ (Σ w + κ)): one per v8 window bucket (switch v9_bucket, ≥ CORRECTION_MINIMUM_BUCKET_SAMPLES) and one
     * per brand (switch v9_brand, ≥ CORRECTION_MINIMUM_BRAND_SAMPLES), each κ chosen on the window's newest quarter
     * (fitted on the older three quarters, the least Huber loss of CORRECTION_KAPPA_GRID). Then the window around the
     * moved centre (σ² by non-negative least squares on [spread², 1, a term per gap bucket], the standardised errors'
     * quantiles by v8's keys) - like v8's.
     *
     * The inputs are scalar arrays on the history (RepeatHistory::load(withVolumes: true)); nothing of v8's first-try
     * views is read again.
     *
     * @param array<int, float> $shifts v8's log shift by RepeatHistory row
     * @return array{0: CandidateModelParameters, 1: array<string, int|float|string>}
     */
    public function fitRepeatCorrection(RepeatHistory $repeats, array $shifts, CandidateModelParameters $parameters, CandidateFeatures $features, float $to, bool $playerTerms = false): array
    {
        // v9's correction never has the player terms; v10's is v9's with them (each behind its switch)
        $prefix = $playerTerms ? 'repeat_correction_v10' : 'repeat_correction';
        $summary = [$prefix . '_samples' => count($shifts)];
        $skill = $parameters->repeatSkill;

        if ($skill === null || count($shifts) < self::MINIMUM_SAMPLES || !$repeats->hasVolumes()) {
            return [$parameters, $summary];
        }

        $edges = $skill->consistencyEdges;
        $terms = array_keys(array_filter(
            RepeatCorrectionModel::TERMS,
            static fn (string $switch): bool => $features->on($switch) && ($playerTerms || !in_array($switch, CandidateFeatures::PLAYER_TERMS, true)),
        ));
        [$useBuckets, $useBrands, $recency] = [$features->on('v9_bucket'), $features->on('v9_brand'), $features->on('v9_recency')];
        $halfLife = RepeatCorrectionModel::RECENCY_HALF_LIFE_DAYS * 86400.0;

        $rows = [];
        $design = [];
        $targets = [];
        $weights = [];
        $bucketOf = [];
        $brandOf = [];
        $bucketKeys = [];
        $bucketIndex = [];
        $solved = [];

        foreach ($shifts as $r => $shift) {
            $inputs = $repeats->correctionInputs($r);
            $values = RepeatCorrectionModel::terms($inputs);
            $row = [1.0];

            foreach ($terms as $term) {
                $row[] = $values[$term];
            }

            $key = RepeatCorrectionModel::bucketKey($inputs, $edges);

            if (!isset($bucketIndex[$key])) {
                $bucketIndex[$key] = count($bucketKeys);
                $bucketKeys[] = $key;
            }

            $rows[] = $r;
            $design[] = $row;
            $targets[] = max(-self::RESIDUAL_CLIP, min(self::RESIDUAL_CLIP, log($repeats->seconds[$r] / ($repeats->predicted[$r] * exp($shift)))));
            $weights[] = $recency ? 2.0 ** (-max(0.0, $to - $repeats->solved[$r]) / $halfLife) : 1.0;
            $bucketOf[] = $bucketIndex[$key];
            $brandOf[] = $repeats->brand[$r] ?? -1;
            $solved[] = $repeats->solved[$r];
        }

        $count = count($targets);
        // The newest quarter of the window's repeats: where each offset set's κ is chosen
        $sortedSolved = $solved;
        sort($sortedSolved);
        $holdoutFrom = $sortedSolved[(int) floor(0.75 * ($count - 1))];
        unset($sortedSolved);
        $bucketOffsets = array_fill(0, count($bucketKeys), 0.0);
        $brandOffsets = array_fill(0, count($repeats->brands), 0.0);
        [$bucketKappa, $brandKappa] = [null, null];
        $beta = [];
        $delta = 0.15;

        for ($round = 0; $round < self::CORRECTION_BACKFIT_ROUNDS; $round++) {
            $adjusted = [];

            foreach ($targets as $n => $target) {
                $adjusted[] = $target - $bucketOffsets[$bucketOf[$n]] - ($brandOf[$n] >= 0 ? $brandOffsets[$brandOf[$n]] : 0.0);
            }

            $beta = self::huber($design, $adjusted, $delta, sampleWeights: $weights);
            unset($adjusted);
            $fitted = [];

            foreach ($design as $row) {
                $value = 0.0;

                foreach ($row as $i => $x) {
                    $value += $x * $beta[$i];
                }

                $fitted[] = $value;
            }

            if ($useBuckets) {
                $residuals = [];

                foreach ($targets as $n => $target) {
                    $residuals[] = $target - $fitted[$n] - ($brandOf[$n] >= 0 ? $brandOffsets[$brandOf[$n]] : 0.0);
                }

                $bucketKappa ??= self::correctionKappa($residuals, $bucketOf, $weights, $solved, $holdoutFrom, count($bucketKeys), self::CORRECTION_MINIMUM_BUCKET_SAMPLES, $delta);
                $bucketOffsets = self::shrunkOffsets($residuals, $bucketOf, $weights, count($bucketKeys), $bucketKappa, self::CORRECTION_MINIMUM_BUCKET_SAMPLES, $delta, null);
            }

            if ($useBrands) {
                $residuals = [];

                foreach ($targets as $n => $target) {
                    $residuals[] = $target - $fitted[$n] - $bucketOffsets[$bucketOf[$n]];
                }

                $brandKappa ??= self::correctionKappa($residuals, $brandOf, $weights, $solved, $holdoutFrom, count($repeats->brands), self::CORRECTION_MINIMUM_BRAND_SAMPLES, $delta);
                $brandOffsets = self::shrunkOffsets($residuals, $brandOf, $weights, count($repeats->brands), $brandKappa, self::CORRECTION_MINIMUM_BRAND_SAMPLES, $delta, null);
            }

            unset($residuals, $fitted);
        }

        unset($design, $targets, $weights, $solved);
        $coefficients = [RepeatCorrectionModel::INTERCEPT => round($beta[0] ?? 0.0, 6)];

        foreach ($terms as $index => $term) {
            $coefficients[$term] = round($beta[$index + 1] ?? 0.0, 6);
        }

        $storedBuckets = [];

        foreach ($bucketOffsets as $index => $offset) {
            if (abs($offset) >= 0.0005) {
                $storedBuckets[$bucketKeys[$index]] = round($offset, 5);
            }
        }

        $storedBrands = [];

        foreach ($brandOffsets as $index => $offset) {
            if (abs($offset) >= 0.0005) {
                $storedBrands[$repeats->brands[$index]] = round($offset, 5);
            }
        }

        ksort($storedBuckets);
        ksort($storedBrands);
        $model = new RepeatCorrectionModel($coefficients, $storedBuckets, $storedBrands, $edges);

        $errors = [];

        foreach ($rows as $r) {
            $errors[$r] = log($repeats->seconds[$r] / ($repeats->predicted[$r] * exp($shifts[$r] + $model->shift($repeats->correctionInputs($r)))));
        }

        [$spreadWeight, $constant, $gapTerms, $quantiles] = self::repeatWindowOf($repeats, $errors, $edges);

        $summary += [
            $prefix . '_terms' => implode(' ', array_map(static fn (string $term, float $value): string => sprintf('%s=%.4f', $term, $value), array_keys($coefficients), $coefficients)),
            $prefix . '_buckets' => count($storedBuckets),
            $prefix . '_brands' => count($storedBrands),
            $prefix . '_bucket_kappa' => $bucketKappa ?? '-',
            $prefix . '_brand_kappa' => $brandKappa ?? '-',
            $prefix . '_recency' => $recency ? sprintf('%.0f d', RepeatCorrectionModel::RECENCY_HALF_LIFE_DAYS) : 'flat',
        ];
        $model = $model->withWindow($spreadWeight, $constant, $gapTerms, $quantiles, $summary);

        return [$playerTerms ? $parameters->with(repeatCorrectionV10: $model) : $parameters->with(repeatCorrection: $model), $summary];
    }

    /**
     * The window around a repeat model's centre (v9, v10, v11), from its window's errors: σ² on [spread², 1, a term per gap
     * bucket] by non-negative least squares, then the standardised errors' quantiles by v8's keys.
     *
     * @param array<int, float> $errors ln(seconds ÷ centre) by RepeatHistory row
     * @param list<float> $edges the repeat spread's quartile edges
     * @return array{0: float, 1: float, 2: array<string, float>, 3: array<string, array{0: float, 1: float, 2: float, 3: float}>}
     */
    private static function repeatWindowOf(RepeatHistory $repeats, array $errors, array $edges): array
    {
        $gaps = array_slice(RepeatSkillModel::GAP_BUCKETS, 1);
        $normal = new NormalEquations(2 + count($gaps));

        foreach ($errors as $r => $error) {
            $gap = RepeatSkillModel::gapBucket($repeats->gapDays[$r]);
            $row = [$repeats->spread[$r] ** 2, 1.0];

            foreach ($gaps as $candidateGap) {
                $row[] = $gap === $candidateGap ? 1.0 : 0.0;
            }

            $normal->add($row, min(abs($error), self::RESIDUAL_CLIP) ** 2);
        }

        $solution = $normal->solveNonNegative();
        $gapTerms = [];

        foreach ($gaps as $index => $gap) {
            $gapTerms[$gap] = round($solution[2 + $index], 6);
        }

        $window = new RepeatCorrectionModel([], [], [], $edges, round($solution[0], 6), round($solution[1], 6), $gapTerms);
        $byKey = [];

        foreach ($errors as $r => $error) {
            $gap = RepeatSkillModel::gapBucket($repeats->gapDays[$r]);
            $z = $error / $window->sigma($repeats->spread[$r], $gap);

            foreach (RepeatSkillModel::keys(WindowBucket::quartile($repeats->spread[$r], $edges), $repeats->group[$r], $gap) as $key) {
                $byKey[$key][] = $z;
            }
        }

        return [$window->spreadWeight, $window->constant, $gapTerms, self::quantileTable($byKey)];
    }

    /**
     * v11's refinement (RepeatRefinementModel, README "Candidate v11"): on the residuals of v10's centre, one Huber fit
     * (δ 0.15, clipped and recency-weighted like v9's) per gap group of [1, ln(1 + days), the kept terms], then the window
     * around the moved centre. A group with too few repeats has no coefficients - v10's centre there.
     *
     * @param array<int, float> $shifts v8's log shift by RepeatHistory row
     * @return array{0: CandidateModelParameters, 1: array<string, int|float|string>}
     */
    public function fitRepeatRefinement(RepeatHistory $repeats, array $shifts, CandidateModelParameters $parameters, CandidateFeatures $features, float $to): array
    {
        $v10 = $parameters->repeatCorrectionV10;

        if ($v10 === null || count($shifts) < self::MINIMUM_SAMPLES || !$repeats->hasVolumes()) {
            return [$parameters, []];
        }

        $terms = array_keys(array_filter(RepeatRefinementModel::TERMS, static fn (null|string $switch): bool => $switch === null || $features->on($switch)));
        $halfLife = RepeatCorrectionModel::RECENCY_HALF_LIFE_DAYS * 86400.0;
        $coefficients = [];
        $summary = ['repeat_refinement_samples' => count($shifts)];

        foreach (RepeatRefinementModel::GAP_GROUPS as $group) {
            [$design, $targets, $weights] = [[], [], []];

            foreach ($shifts as $r => $shift) {
                $inputs = RepeatRefinementModel::gapGroup($repeats->gapDays[$r]) === $group ? $repeats->refinementInputs($r) : null;

                if ($inputs === null) {
                    continue;
                }

                $logCentre = log($repeats->predicted[$r]) + $shift + $v10->shift($repeats->correctionInputs($r));
                $values = RepeatRefinementModel::terms($inputs, $logCentre);
                $row = [1.0];

                foreach ($terms as $term) {
                    $row[] = $values[$term];
                }

                $design[] = $row;
                $targets[] = max(-self::RESIDUAL_CLIP, min(self::RESIDUAL_CLIP, log($repeats->seconds[$r]) - $logCentre));
                $weights[] = 2.0 ** (-max(0.0, $to - $repeats->solved[$r]) / $halfLife);
            }

            if (count($targets) < self::MINIMUM_SAMPLES) {
                continue;
            }

            $beta = self::huber($design, $targets, 0.15, sampleWeights: $weights);
            $coefficients[$group] = [RepeatRefinementModel::INTERCEPT => round($beta[0], 6)];

            foreach ($terms as $index => $term) {
                $coefficients[$group][$term] = round($beta[$index + 1], 6);
            }

            $summary['repeat_refinement_' . $group] = implode(' ', array_map(static fn (string $term, float $value): string => sprintf('%s=%.4f', $term, $value), array_keys($coefficients[$group]), $coefficients[$group]));
        }

        unset($design, $targets, $weights);

        if ($coefficients === []) {
            return [$parameters, $summary];
        }

        $model = new RepeatRefinementModel($coefficients, $v10->consistencyEdges);
        $errors = [];

        foreach ($shifts as $r => $shift) {
            $inputs = $repeats->refinementInputs($r);

            if ($inputs === null) {
                continue;
            }

            $logCentre = log($repeats->predicted[$r]) + $shift + $v10->shift($repeats->correctionInputs($r));
            $errors[$r] = log($repeats->seconds[$r]) - $logCentre - $model->shift($inputs, $logCentre);
        }

        [$spreadWeight, $constant, $gapTerms, $quantiles] = self::repeatWindowOf($repeats, $errors, $v10->consistencyEdges);

        return [$parameters->with(repeatRefinement: $model->withWindow($spreadWeight, $constant, $gapTerms, $quantiles, $summary)), $summary];
    }

    /**
     * The κ of a shrunk offset set (v9): fitted on the window's older three quarters, the least recency-weighted Huber
     * loss on its newest quarter.
     *
     * @param list<float> $residuals
     * @param list<int> $groupOf the group of each residual (-1 = none)
     * @param list<float> $weights
     * @param list<float> $solved
     */
    private static function correctionKappa(array $residuals, array $groupOf, array $weights, array $solved, float $holdoutFrom, int $groups, int $minimum, float $delta): float
    {
        $best = null;
        $bestKappa = (float) self::CORRECTION_KAPPA_GRID[0];

        foreach (self::CORRECTION_KAPPA_GRID as $kappa) {
            $offsets = self::shrunkOffsets($residuals, $groupOf, $weights, $groups, (float) $kappa, $minimum, $delta, static fn (int $n): bool => $solved[$n] < $holdoutFrom);
            $loss = 0.0;

            foreach ($residuals as $n => $residual) {
                if ($solved[$n] < $holdoutFrom) {
                    continue;
                }

                $error = abs($residual - ($groupOf[$n] >= 0 ? $offsets[$groupOf[$n]] : 0.0));
                $loss += $weights[$n] * ($error <= $delta ? 0.5 * $error ** 2 : $delta * ($error - 0.5 * $delta));
            }

            if ($best === null || $loss < $best) {
                [$best, $bestKappa] = [$loss, (float) $kappa];
            }
        }

        return $bestKappa;
    }

    /**
     * Σ w h r ÷ (Σ w h + κ) per group (h = the Huber weight of the residual: 1 within δ, δ ÷ |r| beyond) - 0 for a group
     * with fewer than $minimum residuals.
     *
     * @param list<float> $residuals
     * @param list<int> $groupOf
     * @param list<float> $weights
     * @param null|\Closure(int): bool $include which residuals count (null = every one)
     * @return list<float>
     */
    private static function shrunkOffsets(array $residuals, array $groupOf, array $weights, int $groups, float $kappa, int $minimum, float $delta, null|\Closure $include): array
    {
        $sums = array_fill(0, $groups, 0.0);
        $weightSums = array_fill(0, $groups, 0.0);
        $counts = array_fill(0, $groups, 0);

        foreach ($residuals as $n => $residual) {
            $group = $groupOf[$n];

            if ($group < 0 || ($include !== null && !$include($n))) {
                continue;
            }

            $absolute = abs($residual);
            $weight = $weights[$n] * ($absolute <= $delta ? 1.0 : $delta / $absolute);
            $sums[$group] += $weight * $residual;
            $weightSums[$group] += $weight;
            $counts[$group]++;
        }

        $offsets = [];

        foreach ($sums as $group => $sum) {
            $offsets[] = $counts[$group] >= $minimum ? $sum / ($weightSums[$group] + $kappa) : 0.0;
        }

        return $offsets;
    }

    /**
     * A robust linear fit (Huber, iteratively reweighted least squares) with a tiny ridge on every coefficient but the
     * first (the intercept) - what v8's repeat coefficients are fitted with; $sampleWeights (v9's recency) multiply the
     * Huber weights (null = every sample alike - v8's fit, untouched).
     *
     * @param list<list<float>> $design
     * @param list<float> $targets
     * @param null|list<float> $sampleWeights
     * @return list<float>
     */
    public static function huber(array $design, array $targets, float $delta = 0.15, int $iterations = 30, float $ridge = 0.001, null|array $sampleWeights = null): array
    {
        $size = count($design[0] ?? []);
        $weights = $sampleWeights ?? array_fill(0, count($targets), 1.0);
        $beta = array_fill(0, $size, 0.0);

        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            $gram = array_fill(0, $size, array_fill(0, $size, 0.0));
            $moment = array_fill(0, $size, 0.0);

            foreach ($design as $n => $row) {
                $w = $weights[$n];

                for ($i = 0; $i < $size; $i++) {
                    $moment[$i] += $w * $row[$i] * $targets[$n];

                    for ($j = $i; $j < $size; $j++) {
                        $gram[$i][$j] += $w * $row[$i] * $row[$j];
                    }
                }
            }

            for ($i = 0; $i < $size; $i++) {
                for ($j = 0; $j < $i; $j++) {
                    $gram[$i][$j] = $gram[$j][$i];
                }

                if ($i > 0) {
                    $gram[$i][$i] += $ridge;
                }
            }

            $beta = TasteFitter::solve($gram, $moment);

            foreach ($design as $n => $row) {
                $fitted = 0.0;

                foreach ($row as $i => $x) {
                    $fitted += $x * $beta[$i];
                }

                $residual = abs($targets[$n] - $fitted);
                $weights[$n] = $residual <= $delta ? 1.0 : $delta / max($residual, 1e-9);

                if ($sampleWeights !== null) {
                    $weights[$n] *= $sampleWeights[$n];
                }
            }
        }

        return $beta;
    }

    /**
     * The posterior (or, switched off, the shown model's median from 5 on) of a sample with the fitted variances.
     *
     * @return array{0: float, 1: float}
     */
    private function logDifficulty(CandidateSamples $samples, int $s, CandidateModelParameters $parameters): array
    {
        $features = $parameters->features();
        $evidence = $samples->evidence($s);

        if ($features->on('posterior_all_k') === false && $evidence->k >= TimePredictionCalculator::RATED_INDICES && $samples->median($s) !== null && $evidence->weightSum > 0.0) {
            return [$samples->median($s), 1.0 / $evidence->weightSum];
        }

        return $evidence->posterior($samples->priorLog($s), self::samplePriorVariance($samples, $s, $parameters));
    }

    /**
     * @param array<string, list<float>> $byKey
     * @return array<string, array{0: float, 1: float, 2: float, 3: float}>
     */
    private static function quantileTable(array $byKey): array
    {
        $table = [];

        foreach ($byKey as $key => $values) {
            if (count($values) < self::MINIMUM_KEY_SAMPLES) {
                continue;
            }

            sort($values);
            $table[$key] = [
                round(PredictionModelFitter::quantile($values, 0.10), 4),
                round(PredictionModelFitter::quantile($values, 0.25), 4),
                round(PredictionModelFitter::quantile($values, 0.75), 4),
                round(PredictionModelFitter::quantile($values, 0.90), 4),
            ];
        }

        return $table;
    }
}
