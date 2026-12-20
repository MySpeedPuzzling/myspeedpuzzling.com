<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\OnlineAdvanceEvent;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;

/**
 * What a run of a solve recorded in advance came to, from its events (docs/features/online-competitions/venue-parts.md
 * §7) - with the rules of a live round: which Done counts (OnlineFinishRule), what came too late to be believed by itself
 * (OnlineLateReport), a clock that was wrong (OnlineReviewAssessment::isClockAhead()).
 */
final readonly class OnlineAdvanceOutcome
{
    /**
     * @param list<string> $looks why a host must look before accepting - never accepted without saying so
     */
    private function __construct(
        public null|OnlineFinish $finish,
        public null|int $pieces,
        public null|OnlineUnfinishedMeasure $measure,
        public null|OnlineLateReport $late,
        public bool $clockAhead,
        public int $finishes,
        public array $looks,
    ) {
    }

    public const string LOOK_LATE = 'late';
    public const string LOOK_CLOCK_AHEAD = 'clock_ahead';
    public const string LOOK_SEVERAL = 'several_taps';

    /**
     * @param list<OnlineAdvanceEvent> $events
     */
    public static function of(OnlineAdvanceRun $run, array $events): self
    {
        $rows = array_map(static fn (OnlineAdvanceEvent $event): array => [
            'id' => $event->id->toString(),
            'type' => $event->type->value,
            'device_id' => $event->deviceId,
            'client_ms' => $event->clientMs,
            'received_at_ms' => $event->receivedAtMs,
            'payload' => $event->payload,
        ], $events);

        if ($run->startedAtMs === null) {
            return new self(null, null, null, null, false, 0, []);
        }

        $rule = OnlineFinishRule::of(
            OnlineFinishRule::tapsFromEvents($rows),
            keepPuzzlingTakesBack: true,
            fromMs: $run->startedAtMs,
            toMs: $run->endsAtMs,
        );
        $finish = $rule->finish;
        $pieces = null;

        if ($finish === null) {
            foreach ($events as $event) {
                if ($event->type === OnlineEventType::TimeUpPieces && $event->clientMs >= $run->startedAtMs) {
                    $pieces = $event;
                }
            }
        }

        $late = null;
        $clockAhead = false;

        if ($finish !== null) {
            foreach ($events as $event) {
                if ($event->id->toString() === $finish->eventId) {
                    $late = OnlineLateReport::of(OnlineLateReport::DONE, $finish->eventId, $event->clientMs, $event->receivedAtMs);
                    $clockAhead = OnlineReviewAssessment::isClockAhead($event->clientMs, $event->receivedAtMs);
                }
            }
        } elseif ($pieces !== null) {
            // Counted after the end, at leisure: late only against the moment it was typed
            $late = OnlineLateReport::ofPieces($rows, $run->startedAtMs);
        }

        $reported = $pieces?->payload['pieces'] ?? null;
        $measure = $pieces?->payload['measure'] ?? null;

        return new self(
            finish: $finish,
            pieces: is_numeric($reported) ? (int) $reported : null,
            measure: is_string($measure) ? OnlineUnfinishedMeasure::tryFrom($measure) : null,
            late: $late,
            clockAhead: $clockAhead,
            finishes: $rule->countingFinishes,
            looks: array_values(array_filter([
                $late !== null ? self::LOOK_LATE : null,
                $clockAhead ? self::LOOK_CLOCK_AHEAD : null,
                $rule->countingFinishes > 1 ? self::LOOK_SEVERAL : null,
            ])),
        );
    }

    /**
     * The undo window of the last Done is over - before it nothing is sent
     */
    public function isSettled(int $nowMs): bool
    {
        return $this->finish === null || $nowMs >= $this->finish->lastMomentMs + OnlineFinishRule::UNDO_WINDOW_MS;
    }
}
