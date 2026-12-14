<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The friendly zones of a prediction (docs/features/insights/prediction-feel.md), read from the two shown ranges only -
 * the 50 % window and the 80 % range, both rounded by PredictionWindow. Nothing is computed anew, so a frozen prediction
 * keeps its zones, and the recap and the puzzle page cannot disagree.
 *
 * "Under X": a time exactly on a line belongs to the calmer side of it on the fast side, and is still inside on the slow
 * side - the rule of PredictionWindow::marginOf().
 *
 * Both ranges are rounded on their own grid, so two ends can meet: that zone is left out. Where the fast lines meet,
 * everything under them is Wow; where the slow ones meet, everything over them took its time. A prediction without an
 * 80 % range (models before v3) has three zones: Great, Pace, Long.
 */
final readonly class PredictionZones
{
    private function __construct(
        public PredictionWindow $window,
        // Under this: Wow; null = no range to tell
        public null|int $wowUnder,
        // Under this: Great; null = the zone is left out
        public null|int $greatUnder,
        public int $paceUntil,
        // Up to this: Within; null = the zone is left out
        public null|int $withinUntil,
    ) {
    }

    public static function of(PredictionWindow $window, null|PredictionWindow $range80): self
    {
        if ($range80 === null) {
            return new self($window, null, $window->lowSeconds, $window->highSeconds, null);
        }

        $hasGreat = $range80->lowSeconds < $window->lowSeconds;

        return new self(
            window: $window,
            wowUnder: $hasGreat ? $range80->lowSeconds : $window->lowSeconds,
            greatUnder: $hasGreat ? $window->lowSeconds : null,
            paceUntil: $window->highSeconds,
            withinUntil: $range80->highSeconds > $window->highSeconds ? $range80->highSeconds : null,
        );
    }

    public function zoneOf(int $seconds): PredictionZone
    {
        return match (true) {
            $this->wowUnder !== null && $seconds < $this->wowUnder => PredictionZone::Wow,
            $this->greatUnder !== null && $seconds < $this->greatUnder => PredictionZone::Great,
            $seconds <= $this->paceUntil => PredictionZone::Pace,
            $this->withinUntil !== null && $seconds <= $this->withinUntil => PredictionZone::Within,
            default => PredictionZone::Long,
        };
    }

    /**
     * The zones of this prediction from the fastest, each with the line it ends at (null for the open last one)
     *
     * @return non-empty-list<array{zone: PredictionZone, end: null|int}>
     */
    public function zones(): array
    {
        $zones = [];

        if ($this->wowUnder !== null) {
            $zones[] = ['zone' => PredictionZone::Wow, 'end' => $this->wowUnder];
        }

        if ($this->greatUnder !== null) {
            $zones[] = ['zone' => PredictionZone::Great, 'end' => $this->greatUnder];
        }

        $zones[] = ['zone' => PredictionZone::Pace, 'end' => $this->paceUntil];

        if ($this->withinUntil !== null) {
            $zones[] = ['zone' => PredictionZone::Within, 'end' => $this->withinUntil];
        }

        $zones[] = ['zone' => PredictionZone::Long, 'end' => null];

        return $zones;
    }

    /**
     * The lines between the zones, from the fastest
     *
     * @return non-empty-list<int>
     */
    public function lines(): array
    {
        $lines = array_values(array_filter([$this->wowUnder, $this->greatUnder], static fn (null|int $line): bool => $line !== null));
        $lines[] = $this->paceUntil;

        if ($this->withinUntil !== null) {
            $lines[] = $this->withinUntil;
        }

        return $lines;
    }

    /**
     * The outer range as the bar draws it: never narrower than the likely window. Null without an 80 % range.
     */
    public function outerRange(): null|PredictionWindow
    {
        if ($this->wowUnder === null) {
            return null;
        }

        return $this->window->stretchedTo($this->wowUnder, $this->withinUntil ?? $this->paceUntil);
    }
}
