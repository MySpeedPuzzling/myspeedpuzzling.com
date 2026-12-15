<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use LogicException;

/**
 * The friendly zones of a prediction (docs/features/insights/prediction-feel.md), read from the two shown ranges only -
 * the 50 % window and the 80 % range, both rounded by PredictionWindow. Nothing is computed anew, so a frozen prediction
 * keeps its zones, and the recap and the puzzle page cannot disagree.
 *
 * "Under X": a time exactly on a line belongs to the calmer side of it on the fast side, and is still inside on the slow
 * side - the rule of PredictionWindow::marginOf().
 *
 * Both ranges are rounded on their own grid, so two ends can meet: then the far zone is left out, never the calm one.
 * Where the fast lines meet, everything under them is Great (no Wow for one second); where the slow ones meet,
 * everything over them is still Within (prediction-feel.md, decision 12). A prediction without an 80 % range (models
 * before v3) has three zones: Great, Pace, Long.
 */
final readonly class PredictionZones
{
    /** An open zone (Wow, Long) spans this share of the closed ones' length; a time further out sits at its end */
    public const float OPEN_ZONE_SHARE = 0.5;

    private function __construct(
        public PredictionWindow $window,
        // Under this: Wow; null = no Wow (no wider range, or its line met the Great one)
        public null|int $wowUnder,
        // Under this: Great; null = the zone is left out
        public null|int $greatUnder,
        public int $paceUntil,
        // Up to this: Within; null = the zone is left out
        public null|int $withinUntil,
        // The wider (80 %) range is known - without it there is no Wow and no Within
        public bool $wider = false,
        // The slow lines met after rounding: past the likely window is still Within (open), never Long
        public bool $withinIsOpen = false,
    ) {
    }

    public static function of(PredictionWindow $window, null|PredictionWindow $range80): self
    {
        if ($range80 === null) {
            return new self($window, null, $window->lowSeconds, $window->highSeconds, null);
        }

        // Lines that meet after rounding (small puzzles, a tight range) leave out the far zone, never the calm one: one
        // second under the window is Great, not Wow; one second over it is still inside the wider range, not "longer"
        // (prediction-feel.md, decision 12)
        $hasWow = $range80->lowSeconds < $window->lowSeconds;
        $hasLong = $range80->highSeconds > $window->highSeconds;

        return new self(
            window: $window,
            wowUnder: $hasWow ? $range80->lowSeconds : null,
            greatUnder: $window->lowSeconds,
            paceUntil: $window->highSeconds,
            withinUntil: $hasLong ? $range80->highSeconds : null,
            wider: true,
            withinIsOpen: !$hasLong,
        );
    }

    public function zoneOf(int $seconds): PredictionZone
    {
        return match (true) {
            $this->wowUnder !== null && $seconds < $this->wowUnder => PredictionZone::Wow,
            $this->greatUnder !== null && $seconds < $this->greatUnder => PredictionZone::Great,
            $seconds <= $this->paceUntil => PredictionZone::Pace,
            $this->withinUntil !== null && $seconds <= $this->withinUntil => PredictionZone::Within,
            $this->withinIsOpen => PredictionZone::Within,
            default => PredictionZone::Long,
        };
    }

    /**
     * Where in its own zone a time is: 0 = its fast end, 1 = its slow end
     */
    public function placeInZone(int $seconds): float
    {
        $zone = $this->zoneOf($seconds);
        $lines = $this->lines();
        $open = max(1, (int) round((max($lines) - min($lines)) * self::OPEN_ZONE_SHARE));
        $start = null;

        foreach ($this->zones() as $entry) {
            if ($entry['zone'] === $zone) {
                $from = $start ?? max(0, (int) $entry['end'] - $open);
                $to = $entry['end'] ?? $from + $open;

                return max(0.0, min(1.0, ($seconds - $from) / max(1, $to - $from)));
            }

            $start = $entry['end'];
        }

        throw new LogicException('Every time is in a zone of its prediction.');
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

        if (!$this->withinIsOpen) {
            $zones[] = ['zone' => PredictionZone::Long, 'end' => null];
        } else {
            $zones[] = ['zone' => PredictionZone::Within, 'end' => null];
        }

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
        if (!$this->wider) {
            return null;
        }

        return $this->window->stretchedTo($this->wowUnder ?? $this->greatUnder ?? $this->window->lowSeconds, $this->withinUntil ?? $this->paceUntil);
    }
}
