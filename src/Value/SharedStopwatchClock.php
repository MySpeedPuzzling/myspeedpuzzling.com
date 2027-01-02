<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\UuidInterface;

/**
 * One clock on several phones, and which taps count (docs/features/stopwatch.md "The same clock"). A tap says which one it was made
 * on. It counts when that is still the last one, whenever it arrives, and at its own moment. Phones work with the same rule before the
 * server has answered: assets/stopwatch_same_clock.js, and tests/stopwatch-same-clock.json is read by both tests.
 *
 * Milliseconds since 1970 by the server's clock
 */
final class SharedStopwatchClock
{
    /** Two people who stop, or start, together: the earlier moment counts, whoever is heard first */
    public const int AT_ONCE_MS = 10_000;

    /** The moment of a Stop has travelled through two clocks. What its phone showed is exact, as long as it is about the same */
    public const int SHOWN_TOLERANCE_MS = 1_500;

    /**
     * @param list<array{int, null|int}> $laps from and to
     */
    public function __construct(
        public private(set) StopwatchStatus $status = StopwatchStatus::NotStarted,
        public private(set) array $laps = [],
        public private(set) null|UuidInterface $tapId = null,
        public private(set) null|UuidInterface $tapBefore = null,
    ) {
    }

    public function hear(StopwatchTap $tap, int $nowMs): StopwatchTapOutcome
    {
        if ($this->status === StopwatchStatus::Finished) {
            return StopwatchTapOutcome::NotCounted;
        }

        if ($this->tapId !== null && $tap->id->equals($this->tapId)) {
            return StopwatchTapOutcome::Known;
        }

        // A phone's clock may be ahead
        $atMs = min($tap->atMs, $nowMs);

        if (self::isSame($tap->madeOn, $this->tapId) === false) {
            return $this->movesTheLastOne($tap, $atMs) ? StopwatchTapOutcome::Earlier : StopwatchTapOutcome::NotCounted;
        }

        $last = array_key_last($this->laps);

        if ($tap->action === StopwatchTapAction::Start && $this->status === StopwatchStatus::NotStarted) {
            $this->laps = [[$atMs, null]];
            $this->status = StopwatchStatus::Running;
        } elseif ($tap->action === StopwatchTapAction::Stop && $this->status === StopwatchStatus::Running && $last !== null) {
            $this->laps[$last][1] = max($this->laps[$last][0], $this->momentOfStop($tap, $atMs));
            $this->status = StopwatchStatus::Paused;
        } elseif ($tap->action === StopwatchTapAction::Continue && $this->status === StopwatchStatus::Paused && $last !== null) {
            $this->laps[] = [max($atMs, (int) $this->laps[$last][1]), null];
            $this->status = StopwatchStatus::Running;
        } else {
            return StopwatchTapOutcome::NotCounted;
        }

        $this->tapBefore = $this->tapId;
        $this->tapId = $tap->id;

        return StopwatchTapOutcome::Counted;
    }

    /**
     * The finished laps
     */
    public function totalMs(): int
    {
        return array_sum(array_map(static fn (array $lap): int => $lap[1] === null ? 0 : $lap[1] - $lap[0], $this->laps));
    }

    public function runningSinceMs(): null|int
    {
        $last = array_key_last($this->laps);

        return $last === null || $this->laps[$last][1] !== null ? null : $this->laps[$last][0];
    }

    /**
     * Where the last tap has put the clock. "Keep going" sends this moment back, so that no millisecond is lost
     */
    public function lastMomentMs(): null|int
    {
        $last = array_key_last($this->laps);

        return $last === null ? null : $this->laps[$last][1] ?? $this->laps[$last][0];
    }

    /**
     * Only the last tap can be moved, so nothing stands on it yet
     */
    private function movesTheLastOne(StopwatchTap $tap, int $atMs): bool
    {
        $last = array_key_last($this->laps);

        if ($this->tapId === null || $last === null || self::isSame($tap->madeOn, $this->tapBefore) === false) {
            return false;
        }

        if ($tap->action === StopwatchTapAction::Stop && $this->status === StopwatchStatus::Paused) {
            $was = (int) $this->laps[$last][1];
            $is = $this->momentOfStop($tap, $atMs);

            if ($is >= $was || $was - $is > self::AT_ONCE_MS) {
                return false;
            }

            $this->laps[$last][1] = max($this->laps[$last][0], $is);

            return true;
        }

        if ($tap->action === StopwatchTapAction::Start && $this->status === StopwatchStatus::Running && count($this->laps) === 1) {
            $was = $this->laps[$last][0];

            if ($atMs >= $was || $was - $atMs > self::AT_ONCE_MS) {
                return false;
            }

            $this->laps[$last][0] = $atMs;

            return true;
        }

        return false;
    }

    /**
     * By what its phone showed, if that is about the same. It may lie before the lap: a phone's clock can be wrong
     */
    private function momentOfStop(StopwatchTap $tap, int $atMs): int
    {
        $from = $this->laps[array_key_last($this->laps) ?? 0][0];
        $before = 0;

        foreach (array_slice($this->laps, 0, -1) as [$start, $end]) {
            $before += (int) $end - $start;
        }

        $lengthMs = $atMs - $from;

        if ($tap->shownTotalMs !== null && abs($tap->shownTotalMs - $before - $lengthMs) <= self::SHOWN_TOLERANCE_MS) {
            return $from + $tap->shownTotalMs - $before;
        }

        return $atMs;
    }

    private static function isSame(null|UuidInterface $one, null|UuidInterface $other): bool
    {
        return $one === null ? $other === null : $other !== null && $one->equals($other);
    }
}
