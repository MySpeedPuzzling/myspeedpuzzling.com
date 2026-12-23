<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;

/**
 * A round's clock as the online rounds read it (docs/features/online-competitions/README.md §5.1) - one answer to "has
 * it started, is it running, is it over", from the round's stopwatch columns at a given moment:
 * - waiting: no start yet
 * - scheduled: a start in the future - the countdown (stopwatch status `scheduled`, or `running` with a future start)
 * - running: started, not stopped, before the time limit
 * - ended: stopped (an online round has no resume - "End now" ends it), or the time limit has passed
 *
 * "Counting down or running" is not decided here: RoundStopwatchStatus::at() is the one rule, which every stopwatch
 * reader follows too - this adds the online meaning of the end (stopped, or the time limit reached; for an in-person
 * round `stopped` means paused). Moments are epoch milliseconds; the columns hold whole seconds, so a moment is exact
 * once stored. The phones never trust `status` alone - they derive the screen from the moments and their synced clock.
 * The state hash is made of the stored values only (stateHash()) - the one hash of a round's stopwatch state, also in
 * every stopwatch payload (RoundStopwatchState).
 *
 * Extra time (docs/features/online-competitions/extra-time.md): "ended" stays the time limit (or the stop before it) for
 * every reader - `status`, `endsAtMs` and hasEnded() mean what they always meant. A clock built with the online round's
 * extra minutes (ofOnlineRound()) also knows the end of the extra time (`extraEndsAtMs`), and each rule that runs on to
 * it asks for it on purpose (finalEndsAtMs(), isInExtraTime(), isOverForEverybody()). Without extra time - the setting
 * off, an "End now" before the limit, a clock built without the minutes - `extraEndsAtMs` is null and those answers are
 * the plain end's. The extra minutes are not in the state hash: they are fixed from the start (OnlineRound::
 * extraTimeLockedAt()) and travel in the round's settings and their hash (OnlineParticipantSettings).
 */
final readonly class RoundClock
{
    public const string WAITING = 'waiting';
    public const string SCHEDULED = 'scheduled';
    public const string RUNNING = 'running';
    public const string ENDED = 'ended';

    /**
     * @param self::WAITING|self::SCHEDULED|self::RUNNING|self::ENDED $status
     */
    private function __construct(
        public string $status,
        // The column as stored: null, 'scheduled', 'running' or 'stopped' - only the state hash reads it
        public null|string $stopwatchStatus,
        public null|int $startedAtMs,
        public null|int $stoppedAtMs,
        // When the round ends or ended: the stop when it came before the time limit, the time limit otherwise
        public null|int $endsAtMs,
        public int $minutesLimit,
        // When the extra time after the limit ends or ended (extra-time.md): the limit + the extra minutes, or a stop
        // inside the extra time ("End the extra time now"); null = no extra time
        public null|int $extraEndsAtMs = null,
        // The limit has passed and the extra time still runs
        private bool $inExtraTime = false,
    ) {
    }

    /**
     * @param null|int $extraMinutes the online round's extra time (OnlineRound::$extraMinutes) - null: none, the clock
     *                               every reader had before extra time
     */
    public static function fromRound(CompetitionRound $round, DateTimeImmutable $now, null|int $extraMinutes = null): self
    {
        return self::fromStopwatch(
            $round->stopwatchStatus,
            $round->stopwatchStartedAt,
            $round->stopwatchStoppedAt,
            $round->minutesLimit ?? 0, // only an imported round has no limit - it is never timed
            $now,
            $extraMinutes,
        );
    }

    /**
     * The clock of an online round with its extra time (extra-time.md)
     */
    public static function ofOnlineRound(OnlineRound $onlineRound, DateTimeImmutable $now): self
    {
        return self::fromRound($onlineRound->round, $now, $onlineRound->extraMinutes);
    }

    /**
     * The same from the stopwatch columns as stored - for a reader that has the row, not the entity
     * (GetRoundStopwatchState).
     */
    public static function fromStopwatch(
        null|string $stopwatchStatus,
        null|DateTimeImmutable $startedAt,
        null|DateTimeImmutable $stoppedAt,
        int $minutesLimit,
        DateTimeImmutable $now,
        null|int $extraMinutes = null,
    ): self {
        $nowMs = self::milliseconds($now);
        $startedAtMs = $startedAt === null ? null : $startedAt->getTimestamp() * 1000;
        $stoppedAtMs = $stoppedAt === null ? null : $stoppedAt->getTimestamp() * 1000;
        $limitEndsAtMs = $startedAtMs === null ? null : $startedAtMs + $minutesLimit * 60_000;
        $stopped = $stopwatchStatus === RoundStopwatchStatus::STOPPED;

        $status = match (true) {
            $startedAtMs === null => self::WAITING,
            $stopped => self::ENDED,
            default => match (RoundStopwatchStatus::at($stopwatchStatus, $startedAt, $now)) {
                RoundStopwatchStatus::SCHEDULED => self::SCHEDULED,
                RoundStopwatchStatus::RUNNING => $nowMs >= $limitEndsAtMs ? self::ENDED : self::RUNNING,
                // A start without a status - never written by the app: no start to count from
                default => self::WAITING,
            },
        };

        $endsAtMs = $limitEndsAtMs;

        if ($stopped && $stoppedAtMs !== null && $limitEndsAtMs !== null) {
            $endsAtMs = min($stoppedAtMs, $limitEndsAtMs);
        }

        // Extra time follows the limit only: "End now" before it ends the round with none, a stop inside it ends it there
        $extraEndsAtMs = null;

        if ($extraMinutes !== null && $extraMinutes > 0 && $limitEndsAtMs !== null && $minutesLimit > 0) {
            $extraEndsAtMs = $limitEndsAtMs + $extraMinutes * 60_000;

            if ($stopped && $stoppedAtMs !== null) {
                $extraEndsAtMs = $stoppedAtMs > $limitEndsAtMs ? min($stoppedAtMs, $extraEndsAtMs) : null;
            }
        }

        return new self(
            status: $status,
            stopwatchStatus: $stopwatchStatus,
            startedAtMs: $startedAtMs,
            stoppedAtMs: $stoppedAtMs,
            endsAtMs: $endsAtMs,
            minutesLimit: $minutesLimit,
            extraEndsAtMs: $extraEndsAtMs,
            inExtraTime: $status === self::ENDED && $extraEndsAtMs !== null && $nowMs < $extraEndsAtMs,
        );
    }

    public static function milliseconds(DateTimeImmutable $moment): int
    {
        return (int) $moment->format('Uv');
    }

    /**
     * A countdown or a running round - the round a participant's page is about right now
     */
    public function isLive(): bool
    {
        return $this->status === self::SCHEDULED || $this->status === self::RUNNING;
    }

    public function isWaiting(): bool
    {
        return $this->status === self::WAITING;
    }

    public function hasEnded(): bool
    {
        return $this->status === self::ENDED;
    }

    /**
     * The time limit has passed and the extra time still runs (extra-time.md) - false without extra time
     */
    public function isInExtraTime(): bool
    {
        return $this->inExtraTime;
    }

    /**
     * Over for everybody: ended, and no extra time runs any more - hasEnded() without extra time
     */
    public function isOverForEverybody(): bool
    {
        return $this->hasEnded() && $this->inExtraTime === false;
    }

    /**
     * Until when anybody may still be puzzling: the end of the extra time, else the end (extra-time.md)
     */
    public function finalEndsAtMs(): null|int
    {
        return $this->extraEndsAtMs ?? $this->endsAtMs;
    }

    /**
     * A moment after the time limit, inside the extra time (a finish there counts, marked "Extra time")
     */
    public function isInExtraTimeAt(int $momentMs): bool
    {
        return $this->extraEndsAtMs !== null && $this->endsAtMs !== null && $momentMs > $this->endsAtMs && $momentMs <= $this->extraEndsAtMs;
    }

    /**
     * Heartbeat answers carry it - a phone whose own state has another hash fetches the state again (README §5.3). It
     * changes only with a write: the organiser starts, schedules, cancels or ends the round, or changes its time limit.
     *
     * The formula - the one hash of a round's stopwatch state; every place that publishes one calls this (the stopwatch
     * payload RoundStopwatchState too):
     *     substr(sha1(json_encode([stored status, startedAtMs, stoppedAtMs, minutesLimit])), 0, 12)
     * from the stored values only: the column's status (null, 'scheduled', 'running', 'stopped') and the moments in
     * epoch ms (null when not set). Never the derived `status`: that changes at the start moment and at the time limit
     * without any write - with it in the hash every phone's next heartbeat would see a new hash right after the start
     * and all of them would fetch the state in the same second.
     */
    public function stateHash(): string
    {
        return substr(sha1(json_encode([
            $this->stopwatchStatus,
            $this->startedAtMs,
            $this->stoppedAtMs,
            $this->minutesLimit,
        ], JSON_THROW_ON_ERROR)), 0, 12);
    }

    /**
     * `extraEndsAtMs` only for a clock with extra time (extra-time.md) - every other answer stays as it was
     *
     * @return array{status: self::WAITING|self::SCHEDULED|self::RUNNING|self::ENDED, startedAtMs: null|int, stoppedAtMs: null|int, endsAtMs: null|int, minutesLimit: int, stateHash: string, extraEndsAtMs?: int}
     */
    public function toArray(): array
    {
        $clock = [
            'status' => $this->status,
            'startedAtMs' => $this->startedAtMs,
            'stoppedAtMs' => $this->stoppedAtMs,
            'endsAtMs' => $this->endsAtMs,
            'minutesLimit' => $this->minutesLimit,
            'stateHash' => $this->stateHash(),
        ];

        if ($this->extraEndsAtMs !== null) {
            $clock['extraEndsAtMs'] = $this->extraEndsAtMs;
        }

        return $clock;
    }
}
