<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What would have become the result by itself, but reached the server more than OnlineAutoConfirmTiming::MAX_LATE_MS after
 * the moment it claims (Jan, 2026-12-17; docs/features/online-competitions/venue.md §4) - so it waits for a host. Usually a
 * device that was offline: the moment was saved on it and is never changed. No client clock can be proven, though, and
 * the most anybody could win by claiming an earlier moment is exactly this delay - the host sees both and the photos.
 */
final readonly class OnlineLateReport
{
    public const string DONE = 'done';
    // The pieces reported at time-up
    public const string PIECES = 'pieces';
    // "I have not finished" in a round with extra time (extra-time.md): told late, it never counts as stopping at the
    // limit by itself
    public const string STOPPED = 'stopped';

    /**
     * @param self::DONE|self::PIECES|self::STOPPED $kind
     */
    private function __construct(
        public string $kind,
        public string $eventId,
        public int $momentMs,
        // When the server first got it - its own clock, never something a device says
        public int $receivedAtMs,
    ) {
    }

    /**
     * @param self::DONE|self::PIECES|self::STOPPED $kind
     * @return null|self null: it came in time
     */
    public static function of(string $kind, string $eventId, int $momentMs, int $receivedAtMs): null|self
    {
        return $receivedAtMs - $momentMs > OnlineAutoConfirmTiming::MAX_LATE_MS ? new self($kind, $eventId, $momentMs, $receivedAtMs) : null;
    }

    /**
     * The pieces report that counts - the run's latest by its moment, as RecordOnlineEntryEventsHandler keeps it on the
     * entry (of two at one moment, the one that came later)
     *
     * @param list<array{id: string, type: string, client_ms: int, received_at_ms: int, ...}> $events
     */
    public static function ofPieces(array $events, int $runStartedAtMs): null|self
    {
        $latest = null;

        foreach ($events as $event) {
            if ($event['type'] !== OnlineEventType::TimeUpPieces->value || $event['client_ms'] < $runStartedAtMs) {
                continue;
            }

            if ($latest === null || [$event['client_ms'], $event['received_at_ms']] >= [$latest['client_ms'], $latest['received_at_ms']]) {
                $latest = $event;
            }
        }

        return $latest === null ? null : self::of(self::PIECES, strtolower($latest['id']), $latest['client_ms'], $latest['received_at_ms']);
    }

    /**
     * The pieces report that counts came late, else the "I have not finished" that stands (OnlineExtraTime::standingStop())
     * came late - an unfinished result of a round with extra time is decided by both
     *
     * @param list<array{id: string, type: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>, ...}> $events
     */
    public static function ofPiecesOrStop(array $events, int $runStartedAtMs): null|self
    {
        $late = self::ofPieces($events, $runStartedAtMs);

        if ($late !== null) {
            return $late;
        }

        $stop = OnlineExtraTime::standingStop($events, $runStartedAtMs);

        return $stop !== null && $stop->isLate() ? new self(self::STOPPED, $stop->eventId, $stop->momentMs, $stop->receivedAtMs) : null;
    }

    public function lateMs(): int
    {
        return $this->receivedAtMs - $this->momentMs;
    }

    /**
     * @param bool $waiting a host has not decided yet
     * @return array{kind: string, eventId: string, momentMs: int, receivedAtMs: int, lateMs: int, waiting: bool}
     */
    public function toArray(bool $waiting): array
    {
        return [
            'kind' => $this->kind,
            'eventId' => $this->eventId,
            'momentMs' => $this->momentMs,
            'receivedAtMs' => $this->receivedAtMs,
            'lateMs' => $this->lateMs(),
            'waiting' => $waiting,
        ];
    }
}
