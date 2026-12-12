<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Model;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PeakMemory;
use SpeedPuzzling\Web\Value\CandidateFeatures;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\PictureFactors;
use SpeedPuzzling\Web\Value\TasteState;
use SpeedPuzzling\Web\Value\SizeCurve;
use SpeedPuzzling\Web\Value\StatisticalPredictionInputs;

/**
 * A candidate fit between its steps (CandidateModelFitter): the parameters fitted so far, the summary, and - once the
 * window is sampled - everything the remaining steps read, so the caller can release the attempt set, the engines and
 * the priors before them (CandidateModelRecalculator; the daily fit runs in a 512 MB container).
 */
final class CandidateFitProgress
{
    /** @var array<string, int|float|string> */
    public array $summary;
    public null|CandidateSamples $samples = null;
    /** The candidate's current size curve (its last fit's) - kept when this window cannot identify one */
    public null|SizeCurve $previousSizeCurve = null;
    /** @var list<array{0: int, 1: string, 2: float, 3: null|float, 4: int, 5: bool, 6: float}> the window's first tries without the shown rules' pace, for the size curve: [attempt, prior type, prior, median, first tries, at an event, the image estimate's variance] */
    public array $paceless = [];
    /** @var array<string, float> puzzle => its image estimate, for the size curve's own first tries (sample()) */
    public array $fewImageLog = [];
    /** @var array<string, float> puzzle => its candidate brand prior, for the size curve's own first tries (sample()) */
    public array $fewBrandLog = [];
    /** @var list<array{0: StatisticalPredictionInputs, 1: int, 2: bool, 3: array{0: string, 1: string, 2: float, 3: float, 4: null|float, 5: int}}> the window's unboxed first tries: [inputs, seconds, at an event, [player, puzzle, solved, tracked, brand prior, pieces]] */
    public array $unboxed = [];
    /** @var list<array{0: StatisticalPredictionInputs, 1: int, 2: array{0: string, 1: string, 2: float, 3: float, 4: null|float, 5: int}}> the window's repeats' first-try views (v8, RepeatSkillModel): [inputs, the RepeatHistory row, [player, puzzle, solved, tracked, brand prior, pieces]] */
    public array $repeatViews = [];
    public null|RepeatHistory $repeats = null;
    /** @var null|\Closure(array<int, float>): void v8's log shift of each window repeat it moved (RepeatHistory row => shift) - the evaluation's repeats ablation refits only v9's correction on them */
    public null|\Closure $repeatShiftsSink = null;
    /** @var array<string, PictureFactors> puzzle => its current picture's factors and kind - the taste factor (finish()) */
    public array $pictures = [];
    /** @var null|\Closure(string, float, float, TasteState): void every player's taste state after each of their window's first tries, in time order (CandidateModelRecalculator stores them) */
    public null|\Closure $tasteStates = null;
    /** The evaluation's selection deciles: what every player picks, from the raw indices, also with adjusted_pace off (CandidateEngine::$selection) */
    public bool $selectionLabels = false;
    private float $clock;

    public function __construct(
        public CandidateModelParameters $parameters,
        public readonly CandidateFeatures $features,
        public readonly float $from,
        public readonly float $to,
    ) {
        $this->summary = [
            'window_from' => new DateTimeImmutable('@' . (int) $from)->format('Y-m-d'),
            'window_to' => new DateTimeImmutable('@' . (int) $to)->format('Y-m-d'),
            'memory_start_mb' => round(memory_get_usage() / 1048576),
            'resident_peak_start_mb' => PeakMemory::residentMegabytes() ?? '-',
        ];
        $this->clock = microtime(true);
    }

    /**
     * The step's time and memory into the summary; the freed memory handed back before the next step builds its own.
     */
    public function lap(string $step): void
    {
        $this->summary['seconds_' . $step] = round(microtime(true) - $this->clock, 2);
        $this->summary['memory_' . $step . '_mb'] = round(memory_get_usage() / 1048576);
        $this->summary['memory_peak_' . $step . '_mb'] = round(memory_get_peak_usage() / 1048576);
        $this->summary['memory_real_peak_' . $step . '_mb'] = round(memory_get_peak_usage(true) / 1048576);
        $this->summary['resident_peak_' . $step . '_mb'] = PeakMemory::residentMegabytes() ?? '-';
        memory_reset_peak_usage();
        gc_mem_caches();
        $this->clock = microtime(true);
    }

    /**
     * @param array<string, int|float|string> $summary
     */
    public function add(array $summary): void
    {
        $this->summary = [...$this->summary, ...$summary];
    }
}
