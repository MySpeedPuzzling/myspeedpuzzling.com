<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\GroupPredictionFit;
use SpeedPuzzling\Web\Query\GetGroupPredictionInputs;
use SpeedPuzzling\Web\Repository\GroupPredictionFitRepository;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PeakMemory;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;

/**
 * The pair/team model's daily job (`myspeedpuzzling:fit-group-prediction-model`, its own process - nothing of it runs in
 * the shown model's jobs or on the add-time path): every pair/team result loaded once (GroupResultSetLoader), then for
 * every model version side by side (GroupPredictionModel::VERSIONS - v1 keeps being written until a later step switches;
 * v2 without its killed parts; v3 = v2 × e^(correction), built on this run's v2 fit, rows of predictor `group` only -
 * docs/features/pair-team-predictions/README.md "Model v3"):
 * 1. with rows on: the times without rows of the version (or with a changed fingerprint) predicted with **yesterday's**
 *    fit of the version, which has not seen the ones added since - those are the live, out-of-sample rows;
 * 2. the version refitted on everything (group_prediction_fit, a row per version);
 * 3. with rows on and no fit of the version before (its first fill) or $recompute: every reconstructed row of the
 *    version made again with the new fit;
 * 4. the forward path's state of MODEL_VERSION's new fit (GroupForwardState - the pairs'/teams' and members' sums,
 *    whatever the rows switch says), replacing yesterday's in the same transaction as the fit row
 *    (docs/features/puzzle-intelligence/README.md "Pair and team predictions: the forward path").
 * Before all that, the frozen shown predictions (`group_shown`) whose time no longer matches what they were made for are
 * removed (GroupShownPredictions::sweep()) - never recomputed.
 * The versions share the fingerprints (group_prediction_input), read once before any write, so what one version's
 * write updates cannot hide a change from the other. Reads the shown model's τ, writes only its own tables and its own
 * predictors' rows.
 */
readonly final class GroupModelRecalculator
{
    public function __construct(
        private GroupResultSetLoader $loader,
        private GroupPredictionRowsWriter $writer,
        private GetGroupPredictionInputs $getGroupPredictionInputs,
        private GroupPredictionFitRepository $fitRepository,
        private PredictionModelParametersProvider $parametersProvider,
        private GroupForwardStateWriter $stateWriter,
        private GroupShownPredictions $shownPredictions,
        private GroupPredictionModel $model = new GroupPredictionModel(),
    ) {
    }

    /**
     * @return array<string, int|float|string>
     */
    public function run(DateTimeImmutable $now, bool $writeRows, bool $recompute): array
    {
        $startedAt = microtime(true);
        $set = $this->loader->load($now);
        $summary = ['results' => $set->count(), 'predictable' => count(array_filter($set->notPredictable, static fn (int $reason): bool => $reason === 0)), 'load_seconds' => round(microtime(true) - $startedAt, 1), 'resident_after_load_mb' => PeakMemory::residentMegabytes() ?? '-'];
        // The frozen shown predictions whose time changed under them (whatever the rows switch says - they are not this job's rows)
        $summary['shown_removed'] = $this->shownPredictions->sweep($now);
        $stored = $writeRows ? $this->getGroupPredictionInputs->all() : [];
        $tau = $this->parametersProvider->current()->tau;
        $written = 0;
        /** @var array<int, GroupPredictionFit> $fits */
        $fits = [];
        $firstFits = [];

        // 1. Yesterday's fits predict what they have not seen - every version from the same stored state
        foreach (GroupPredictionModel::VERSIONS as $version) {
            $fit = $this->fitRepository->find($version);

            if ($writeRows && $fit !== null) {
                $written += $this->writer->write($set, $this->model->replay($set, $fit->parameters()), $stored, GroupPredictionRowsWriter::CHANGED, $fit->fittedAt, $now, $version);
            }

            if ($fit !== null) {
                $fits[$version] = $fit;
            }
        }

        // 2. Refit
        $fitted = [];

        foreach (GroupPredictionModel::VERSIONS as $version) {
            // v3 = v2 corrected: on top of v2's fit of this run (the same base - not fitted twice)
            $parameters = $version >= 3 && isset($fitted[2])
                ? $this->model->correctFrom($set, (float) $now->getTimestamp(), $fitted[2], self::partsOff($version))
                : $this->model->fit($set, (float) $now->getTimestamp(), $tau, self::partsOff($version), $version);
            $fitted[$version] = $parameters;
            $fit = $fits[$version] ?? null;

            if ($fit === null) {
                $this->fitRepository->save(new GroupPredictionFit($version, $now, $parameters->toArray()));
                $firstFits[$version] = true;
            } else {
                $fit->refit($parameters, $now);
            }

            $summary['v' . $version . '_fit_seconds'] = round(microtime(true) - $startedAt, 1);
        }

        // 3. A version's first fill (or --recompute): its reconstructed rows with the new fit
        foreach (GroupPredictionModel::VERSIONS as $version) {
            if ($writeRows && (isset($firstFits[$version]) || $recompute)) {
                // What step 1 wrote is stored now as written (live where it was) - read it again
                $written += $this->writer->write($set, $this->model->replay($set, $fitted[$version]), $this->getGroupPredictionInputs->all(), GroupPredictionRowsWriter::RECONSTRUCTED, $now, $now, $version);
            }
        }

        // 4. The forward path's state of MODEL_VERSION's new fit
        $forwardStartedAt = microtime(true);
        $forward = $this->stateWriter->write($set, $this->model->forwardState($set, $fitted[GroupPredictionModel::MODEL_VERSION]), GroupPredictionModel::MODEL_VERSION);
        $summary['forward_state_seconds'] = round(microtime(true) - $forwardStartedAt, 1);
        $summary['forward_state_rows'] = implode(' / ', $forward);
        $forgotten = 0;

        if ($writeRows) {
            $current = array_flip($set->id);
            $forgotten = $this->writer->forget(array_values(array_filter(array_keys($stored), static fn (string $timeId): bool => !isset($current[$timeId]))));
        }

        $newest = $fitted[GroupPredictionModel::MODEL_VERSION];

        foreach (isset($fitted[3]) ? $fitted[3]->summary : [] as $key => $value) {
            if (str_starts_with($key, 'correction')) {
                $summary['v3_' . $key] = $value;
            }
        }

        return $summary + $newest->summary + [
            'times_written' => $written,
            'times_forgotten' => $forgotten,
            'seconds' => round(microtime(true) - $startedAt, 1),
            'resident_peak_mb' => PeakMemory::residentMegabytes() ?? '-',
            'php_peak_mb' => round(memory_get_peak_usage(true) / 1048576),
        ];
    }

    /**
     * v1 as it was; v2 without the parts its evaluation killed; v3 = that v2 corrected, without v3's killed parts.
     *
     * @return list<string>
     */
    public static function partsOff(int $version): array
    {
        return match (true) {
            $version >= 3 => [...GroupPredictionModel::KILLED_PARTS, ...GroupPredictionModel::V3_KILLED_PARTS],
            $version >= 2 => GroupPredictionModel::KILLED_PARTS,
            default => [],
        };
    }
}
