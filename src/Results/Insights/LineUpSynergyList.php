<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Insights;

/**
 * Insights "How you do together" - the viewer's pairs and teams against what their solo paces predict, from the
 * pair/team model's stored state (LineUpSynergies). Pairs and teams apart, like with like.
 */
readonly final class LineUpSynergyList
{
    /**
     * @param list<LineUpSynergy> $pairs the latest together first, the ones the viewer archived last
     * @param list<LineUpSynergy> $teams teams of 3+, the same order
     * @param array<int, float> $coordination size => what coordinating costs on a first try (c − 1: 0.18 = +18 %), the sizes listed only (6 = six or more)
     */
    public function __construct(
        public array $pairs,
        public array $teams,
        public array $coordination,
    ) {
    }

    /**
     * No v2 fit or state, or no pair/team: nothing to show (never another model version)
     */
    public static function none(): self
    {
        return new self([], [], []);
    }

    public function isEmpty(): bool
    {
        return $this->pairs === [] && $this->teams === [];
    }

    /**
     * @return list<LineUpSynergy>
     */
    public function all(): array
    {
        return [...$this->pairs, ...$this->teams];
    }

    /**
     * Who the viewer puzzles with most often (the later one on a tie) - an archived one never
     */
    public function mostOften(): null|LineUpSynergy
    {
        $most = null;

        foreach ($this->all() as $lineUp) {
            if ($lineUp->archived === false && ($most === null || $lineUp->resultsTogether > $most->resultsTogether)) {
                $most = $lineUp;
            }
        }

        return $most;
    }

    /**
     * The line-up most faster together, with a number - null when none is
     */
    public function bestMatch(): null|LineUpSynergy
    {
        $best = null;

        foreach ($this->all() as $lineUp) {
            if ($lineUp->isFaster() && $lineUp->effect !== null && ($best === null || $lineUp->effect < (float) $best->effect)) {
                $best = $lineUp;
            }
        }

        return $best;
    }
}
