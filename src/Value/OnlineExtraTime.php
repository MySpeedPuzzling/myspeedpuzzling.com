<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which online results are "in extra time" (docs/features/online-competitions/extra-time.md, Jan 2026-12-23) - the one
 * rule, read by the online confirmation (OnlineResultConfirmation), which writes the mark next to the result. Only a
 * round with extra time (a clock with `extraEndsAtMs`) marks anything: with the setting off every answer is false.
 *
 * - A finish is in extra time when its moment lies after the time limit (RoundClock::isInExtraTimeAt()).
 * - An unfinished result is in extra time when the puzzler kept going: they did not stop within STOP_GRACE_MS after the
 *   limit. Doing nothing at time-up means keeping going. The stop is the moment of "I have not finished"
 *   (`timeup.stopped`, its undo `timeup.stopped.undone` takes it back), else the first pieces report of the run
 *   (`timeup.pieces` - a page from before extra time asks for the pieces at the limit). The pieces may come minutes
 *   later: counting them is no puzzling.
 */
final readonly class OnlineExtraTime
{
    // Jan 2026-12-23: "I have not finished" within 2 minutes after the limit counts as stopping at the limit
    public const int STOP_GRACE_MS = 120_000;

    public static function finishedInExtraTime(RoundClock $clock, int $momentMs): bool
    {
        return $clock->isInExtraTimeAt($momentMs);
    }

    /**
     * @param null|int $stoppedAtMs stopMomentMs() - null: never stopped (kept going until the extra time ran out)
     */
    public static function keptGoing(RoundClock $clock, null|int $stoppedAtMs): bool
    {
        if ($clock->extraEndsAtMs === null || $clock->endsAtMs === null) {
            return false;
        }

        return $stoppedAtMs === null || $stoppedAtMs > $clock->endsAtMs + self::STOP_GRACE_MS;
    }

    /**
     * When the puzzler stopped in the run that began at $runStartedAtMs: the last "I have not finished" not taken back,
     * else the first pieces report - null: neither
     *
     * @param iterable<array{id: string, type: string, client_ms: int, payload: array<string, mixed>}> $events the entry's events, any order
     */
    public static function stopMomentMs(iterable $events, int $runStartedAtMs): null|int
    {
        $stops = [];
        $undone = [];
        $firstPiecesMs = null;

        foreach ($events as $event) {
            if ($event['client_ms'] < $runStartedAtMs) {
                continue;
            }

            if ($event['type'] === OnlineEventType::TimeUpStopped->value) {
                $stops[strtolower($event['id'])] = $event['client_ms'];
            } elseif ($event['type'] === OnlineEventType::TimeUpStoppedUndone->value && is_string($event['payload']['eventId'] ?? null)) {
                $undone[strtolower($event['payload']['eventId'])] = true;
            } elseif ($event['type'] === OnlineEventType::TimeUpPieces->value) {
                $firstPiecesMs = $firstPiecesMs === null ? $event['client_ms'] : min($firstPiecesMs, $event['client_ms']);
            }
        }

        $standing = array_diff_key($stops, $undone);

        return $standing === [] ? $firstPiecesMs : max($standing);
    }
}
