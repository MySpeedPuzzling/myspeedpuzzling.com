<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which online results are "in extra time" (docs/features/online-competitions/extra-time.md, Jan 2026-12-23) - the one
 * rule, read by the online confirmation (OnlineResultConfirmation), which writes the mark next to the result. Only a
 * round with extra time (a clock with `extraEndsAtMs`) marks anything: with the setting off every answer is false.
 *
 * - A finish is in extra time when its moment lies after the time limit (RoundClock::isInExtraTimeAt()).
 * - An unfinished result is in extra time when the puzzler kept going. Only an explicit "I have not finished"
 *   (`timeup.stopped`) not taken back (`timeup.stopped.undone`), tapped within STOP_GRACE_MS after the limit and told to
 *   the server in time (OnlineTimeUpStop::isLate()), counts as stopping at the limit. Doing nothing means keeping going,
 *   and so do pieces reported without a stop - the pieces the phone asks for when the extra time runs out fall inside
 *   the grace when the extra time is that short, and still belong to whoever kept going.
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
     * @param null|OnlineTimeUpStop $stop standingStop() - null: never stopped (kept going until the extra time ran out)
     */
    public static function keptGoing(RoundClock $clock, null|OnlineTimeUpStop $stop): bool
    {
        if ($clock->extraEndsAtMs === null || $clock->endsAtMs === null) {
            return false;
        }

        return $stop === null
            || $stop->isLate()
            || $stop->momentMs > $clock->endsAtMs + self::STOP_GRACE_MS;
    }

    /**
     * How long someone who kept going and did not finish solved (group 4) - their pieces' pace is over this, never over
     * the limit: from the start to their "I have not finished" that stands, or to the end of the extra time when there is
     * none (a host's "End now" inside it included). A stop is kept between the limit and the extra time's end - a late
     * one too: its moment is the puzzler's own word, the best there is. Null without a clock with extra time.
     *
     * @param null|OnlineTimeUpStop $stop standingStop()
     */
    public static function keptGoingSeconds(RoundClock $clock, null|OnlineTimeUpStop $stop): null|int
    {
        if ($clock->startedAtMs === null || $clock->endsAtMs === null || $clock->extraEndsAtMs === null) {
            return null;
        }

        $endMs = $stop === null ? $clock->extraEndsAtMs : max($clock->endsAtMs, min($stop->momentMs, $clock->extraEndsAtMs));

        return intdiv($endMs - $clock->startedAtMs, 1000);
    }

    /**
     * The last "I have not finished" of the run that began at $runStartedAtMs that was not taken back - null: none
     *
     * @param iterable<array{id: string, type: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>, ...}> $events the entry's events, any order
     */
    public static function standingStop(iterable $events, int $runStartedAtMs): null|OnlineTimeUpStop
    {
        /** @var array<string, OnlineTimeUpStop> $stops */
        $stops = [];
        $undone = [];

        foreach ($events as $event) {
            if ($event['client_ms'] < $runStartedAtMs) {
                continue;
            }

            if ($event['type'] === OnlineEventType::TimeUpStopped->value) {
                $id = strtolower($event['id']);
                $stops[$id] = new OnlineTimeUpStop($id, $event['client_ms'], $event['received_at_ms']);
            } elseif ($event['type'] === OnlineEventType::TimeUpStoppedUndone->value && is_string($event['payload']['eventId'] ?? null)) {
                $undone[strtolower($event['payload']['eventId'])] = true;
            }
        }

        $standing = null;

        foreach (array_diff_key($stops, $undone) as $stop) {
            if ($standing === null || [$stop->momentMs, $stop->receivedAtMs] > [$standing->momentMs, $standing->receivedAtMs]) {
                $standing = $stop;
            }
        }

        return $standing;
    }
}
