<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where the earlier runs of a round end in one entry's evidence - the review's timeline shows what came before apart
 * ("Earlier runs"), so a Reset (or a countdown called off) never mixes the old run's "Saw GO" or taps into the current
 * run's moments.
 *
 * A run is one start of the round clock. A Reset stores no moment of its own, so the boundary comes from the events:
 * - `countdown.seen` / `start.seen` carry the start they belong to (`startedAtMs`) - another start than the current
 *   one = an earlier run;
 * - a run's other moments (Finished taps, their undo / keep puzzling, finish candidates, the pieces at time's up) before
 *   the current start belong to an earlier run;
 * - without a current start (after a Reset, nothing started yet) every run moment is an earlier run's.
 *
 * Everything up to the last moment of a run that started (`start.seen`, a tap, a candidate, the pieces) is the earlier
 * runs' - the set-up done for them (consent, ready) included. A countdown called off before GO marks only its own
 * `countdown.seen`: the set-up before it is still this run's. Set-up done after the last earlier moment (a phone readied
 * again after the Reset) is the current run's. A Reset keeps the set-up either way (the entry's ready state is read
 * elsewhere).
 */
final class OnlineEarlierRuns
{
    private const array RUN_MOMENTS = [
        OnlineEventType::FinishCandidate->value,
        OnlineEventType::FinishButton->value,
        OnlineEventType::FinishButtonUndone->value,
        OnlineEventType::FinishButtonContinued->value,
        OnlineEventType::TimeUpPieces->value,
    ];

    private const array START_MOMENTS = [
        OnlineEventType::CountdownSeen->value,
        OnlineEventType::StartSeen->value,
    ];

    /**
     * The client moment (ms) the earlier runs end at - null when the evidence holds none.
     *
     * @param list<array{type: string, client_ms: int, payload: array<string, mixed>, ...}> $events
     */
    public static function untilMs(array $events, null|int $startedAtMs): null|int
    {
        $until = null;

        foreach ($events as $event) {
            // A countdown that never reached GO holds no run - it moves no boundary (isEarlier() marks it alone)
            if ($event['type'] === OnlineEventType::CountdownSeen->value) {
                continue;
            }

            if (self::isEarlierRunMoment($event, $startedAtMs) && ($until === null || $event['client_ms'] > $until)) {
                $until = $event['client_ms'];
            }
        }

        return $until;
    }

    /**
     * Whether one event is an earlier run's: up to untilMs(), or a countdown of another start (one called off)
     *
     * @param array{type: string, client_ms: int, payload: array<string, mixed>, ...} $event
     */
    public static function isEarlier(array $event, null|int $startedAtMs, null|int $untilMs): bool
    {
        if ($untilMs !== null && $event['client_ms'] <= $untilMs) {
            return true;
        }

        return $event['type'] === OnlineEventType::CountdownSeen->value && self::isEarlierRunMoment($event, $startedAtMs);
    }

    /**
     * @param array{type: string, client_ms: int, payload: array<string, mixed>, ...} $event
     */
    private static function isEarlierRunMoment(array $event, null|int $startedAtMs): bool
    {
        if (in_array($event['type'], self::START_MOMENTS, true)) {
            $start = $event['payload']['startedAtMs'] ?? null;

            if (is_int($start)) {
                return $start !== $startedAtMs;
            }

            // An older phone that sent no start: placed by its moment (a countdown is seen at most 10 s before GO)
            return $startedAtMs === null || $event['client_ms'] < $startedAtMs - 10_000;
        }

        if (in_array($event['type'], self::RUN_MOMENTS, true)) {
            return $startedAtMs === null || $event['client_ms'] < $startedAtMs;
        }

        return false;
    }
}
