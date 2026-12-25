<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Exceptions\InvalidPiecesPlaced;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedTotalTimeWithinLimit;

/**
 * An unfinished competition result - the time of a round with a limit ran out (docs/features/competitions-management/
 * unfinished-results-plan.md, "Refined 2026-11-16"). The one rule for every writer (the unfinished add / edit handlers,
 * the event results import, later the API): built only from a round's limit, so it can never exist without one.
 *
 *  - a round with a time limit resolved for the result (no round, no limit: UnfinishedResultNeedsTimeLimit);
 *  - 1 ≤ pieces placed < the puzzle's pieces (InvalidPiecesPlaced - all of them placed is a finished solve);
 *  - a total time, when they finished afterwards, is over the limit (UnfinishedTotalTimeWithinLimit);
 *  - time spent = that total, else how long they kept going into the round's extra time, else the limit;
 *  - the limit itself is kept on the result (time_limit_seconds) - its PPM (UnfinishedPace) and the round's limit it
 *    was recorded under, even once that round's limit changes or the result later finishes afterwards;
 *  - kept going into an online round's extra time (docs/features/online-competitions/extra-time.md, group 4): how long
 *    they solved (kept_going_seconds) - their PPM and estimate are over it, never over the limit. Kept only while it is
 *    over the limit (a limit raised past it makes the result an ordinary one again) and not over a later total.
 *
 * Built before any entity changes - a refused handler must leave nothing behind for a later flush.
 */
final readonly class UnfinishedResult
{
    private function __construct(
        public int $piecesPlaced,
        // The total when they kept going and finished afterwards - display only, never ranked
        public null|int $finishedLaterSeconds,
        // What "time spent puzzling" sums for it (CountsAsSolve::secondsPuzzled())
        public int $secondsSpent,
        // The round's time limit
        public int $timeLimitSeconds,
        // Kept going into the round's extra time: the seconds the pieces were placed in (over the limit) - null = at the
        // limit
        public null|int $keptGoingSeconds = null,
    ) {
    }

    /**
     * @throws UnfinishedResultNeedsTimeLimit
     * @throws InvalidPiecesPlaced
     * @throws UnfinishedTotalTimeWithinLimit
     */
    public static function fromInput(
        int $piecesPlaced,
        null|int $totalSeconds,
        int $puzzlePiecesCount,
        null|int $roundMinutesLimit,
        // OnlineExtraTime::keptGoingSeconds() of the official entry the result is added from - never typed by a person
        null|int $keptGoingSeconds = null,
    ): self {
        if ($roundMinutesLimit === null || $roundMinutesLimit < 1) {
            throw new UnfinishedResultNeedsTimeLimit();
        }

        if ($piecesPlaced < 1 || $piecesPlaced >= $puzzlePiecesCount) {
            throw new InvalidPiecesPlaced($piecesPlaced, $puzzlePiecesCount);
        }

        $limitSeconds = $roundMinutesLimit * 60;

        if ($totalSeconds !== null && $totalSeconds <= $limitSeconds) {
            throw new UnfinishedTotalTimeWithinLimit($totalSeconds, $roundMinutesLimit);
        }

        if ($keptGoingSeconds !== null && ($keptGoingSeconds <= $limitSeconds || ($totalSeconds !== null && $keptGoingSeconds > $totalSeconds))) {
            $keptGoingSeconds = null;
        }

        return new self($piecesPlaced, $totalSeconds, $totalSeconds ?? $keptGoingSeconds ?? $limitSeconds, $limitSeconds, $keptGoingSeconds);
    }

    /**
     * The seconds the pieces were placed in - what their PPM and the estimated finish are worked out over
     */
    public function placedInSeconds(): int
    {
        return $this->keptGoingSeconds ?? $this->timeLimitSeconds;
    }

    public function equals(self $other): bool
    {
        return $this->piecesPlaced === $other->piecesPlaced
            && $this->finishedLaterSeconds === $other->finishedLaterSeconds
            && $this->secondsSpent === $other->secondsSpent
            && $this->timeLimitSeconds === $other->timeLimitSeconds
            && $this->keptGoingSeconds === $other->keptGoingSeconds;
    }
}
