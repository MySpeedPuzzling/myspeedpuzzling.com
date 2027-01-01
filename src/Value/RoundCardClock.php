<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * Where a round stands at a moment, as its card counts it. Read from the stored stopwatch by THE rule for it
 * (RoundStopwatchStatus::at()): a scheduled start writes nothing when it comes, nor does the time limit.
 *
 * Not RoundClock: that one belongs to online timing, where a stop is an end - in a hall it is a pause - and a round
 * without a limit is over at once.
 */
final readonly class RoundCardClock
{
    // Nobody pressed Start: the countdown stands at 0:00 this long. A start after that brings the card back
    private const int WAITS_MS = 30 * 60_000;
    // The end or the result stays this long
    private const int STAYS_MS = 2 * 3_600_000;
    // A round without a time limit: as long as Apple keeps a card
    private const int WITHOUT_LIMIT_MS = 8 * 3_600_000;

    private function __construct(
        public RoundCardPhase $phase,
        public int $goneAtMs,
        public null|int $startsAtMs = null,
        // The moment it would have started without its pauses
        public null|int $runsFromMs = null,
        // The time limit
        public null|int $limitAtMs = null,
        // The last moment anybody may still be puzzling: the limit, online with the extra time
        public null|int $endsAtMs = null,
        // On a stopped clock: what is left of the limit, or, without a limit, what has passed
        public null|int $standsAtMs = null,
        public bool $isPublished = false,
    ) {
    }

    /**
     * @param null|DateTimeImmutable $startsAt by the schedule; null = the time of day is not known
     * @return null|self null = there is nothing to count to yet
     */
    public static function of(
        null|DateTimeImmutable $startsAt,
        null|string $stopwatchStatus,
        null|DateTimeImmutable $stopwatchStartedAt,
        null|DateTimeImmutable $stopwatchStoppedAt,
        null|int $minutesLimit,
        null|DateTimeImmutable $publishedAt,
        bool $isOnline,
        int $extraMinutes,
        DateTimeImmutable $now,
    ): null|self {
        if ($publishedAt !== null) {
            return new self(RoundCardPhase::Over, self::ms($publishedAt) + self::STAYS_MS, isPublished: true);
        }

        $status = RoundStopwatchStatus::at($stopwatchStatus, $stopwatchStartedAt, $now);

        if ($stopwatchStartedAt === null || $status === null || $status === RoundStopwatchStatus::SCHEDULED) {
            $start = $status === RoundStopwatchStatus::SCHEDULED ? $stopwatchStartedAt : $startsAt;

            return $start === null ? null : new self(RoundCardPhase::Waiting, self::ms($start) + self::WAITS_MS, startsAtMs: self::ms($start));
        }

        $from = self::ms($stopwatchStartedAt);
        $limitMs = $minutesLimit !== null && $minutesLimit > 0 ? $minutesLimit * 60_000 : null;
        $limitAt = $limitMs !== null ? $from + $limitMs : null;
        $endsAt = $limitAt !== null ? $limitAt + ($isOnline ? $extraMinutes * 60_000 : 0) : null;

        if ($status === RoundStopwatchStatus::STOPPED && $stopwatchStoppedAt !== null) {
            $stoppedAt = self::ms($stopwatchStoppedAt);

            if ($isOnline) {
                $end = $endsAt !== null ? min($stoppedAt, $endsAt) : $stoppedAt;

                return new self(RoundCardPhase::Over, $end + self::STAYS_MS, runsFromMs: $from, limitAtMs: $limitAt, endsAtMs: $end);
            }

            if ($limitAt === null || $stoppedAt < $limitAt) {
                return new self(RoundCardPhase::Paused, $stoppedAt + self::STAYS_MS, standsAtMs: $limitAt !== null ? $limitAt - $stoppedAt : max(0, $stoppedAt - $from));
            }
        }

        if ($endsAt === null) {
            return new self(RoundCardPhase::Running, $from + self::WITHOUT_LIMIT_MS, runsFromMs: $from);
        }

        return new self(
            self::ms($now) < $endsAt ? RoundCardPhase::Running : RoundCardPhase::Over,
            $endsAt + self::STAYS_MS,
            runsFromMs: $from,
            limitAtMs: $limitAt,
            endsAtMs: $endsAt,
        );
    }

    /**
     * Another one = the clock was moved, stopped or set back, or the results are out: told at once. The start and the end
     * that everybody's card counts to by itself are no such change.
     */
    public function key(): string
    {
        return match (true) {
            $this->isPublished => 'published',
            $this->startsAtMs !== null => 'starts-' . $this->startsAtMs,
            $this->standsAtMs !== null => 'stands-' . $this->standsAtMs,
            default => 'runs-' . $this->runsFromMs . '-' . $this->endsAtMs,
        };
    }

    public function isGoneAt(int $nowMs): bool
    {
        return $this->goneAtMs <= $nowMs;
    }

    /**
     * The next moment at which the card says something else without anybody writing anything
     */
    public function nextTurnMs(int $nowMs): int
    {
        $turns = array_filter(
            [$this->startsAtMs, $this->phase === RoundCardPhase::Running ? $this->endsAtMs : null, $this->goneAtMs],
            static fn (null|int $turn): bool => $turn !== null && $turn > $nowMs,
        );

        return $turns === [] ? $nowMs : min($turns);
    }

    private static function ms(DateTimeImmutable $moment): int
    {
        return $moment->getTimestamp() * 1000;
    }
}
