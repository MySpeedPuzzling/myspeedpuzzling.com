<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which Finished tap is the finish (docs/features/online-competitions/venue.md §4) - one person may compete with two
 * devices (or a pair/team with each member's phone): Done works on every device of the entry that has the controls.
 * One rule, everywhere - the review's suggestion (OnlineReviewAssessment), the automatic confirmation
 * (OnlineAutoConfirmation), the end of a round that holds a page (OnlineAccess), the state every device reads
 * (OnlineRoundState) and its twin on the page (assets/online/compete_flow.js finishOf()), pinned against the same cases
 * (tests/fixtures/online-finish-cases.json):
 *
 * 1. Taps of one run from **different** devices within the undo window (UNDO_WINDOW_MS) are one finish: by moment, a
 *    tap joins the finish before it when its device has no tap in it yet and it lies at most UNDO_WINDOW_MS after that
 *    finish's first tap - and before the moment any tap of that finish was taken back (`takenBackAtMs`: a tap after
 *    an undo or "Keep puzzling" is a new finish, never swallowed by the one taken back). Two taps of one device are
 *    never one finish.
 * 2. Its moment is the earliest of its taps. An undo of any of its taps takes back all of them; "Keep puzzling" too when
 *    `keepPuzzlingTakesBack` (the page and the automatic confirmation - the participant's own word). Without it (the
 *    review's suggestion, which shows a tap the participant continued from, as it always did) such a finish stays,
 *    but any later finish replaces it.
 * 3. Which finish stands is decided in the order the finishes reached the server (`arrivalMs`; a tap not there yet comes
 *    last): a later one replaces it only when one device has taps in both and its moment is later - so one device alone
 *    is exactly what it always was, its last tap not taken back. A finish of another device never replaces one that
 *    stands: neither a later one, nor one that arrives late with an earlier moment (a phone that was offline) - that one
 *    is listed in `earlierElsewhere` for the host.
 * 4. A result confirmed from a tap of the finish that stands (`confirmedMomentMs` = the moment of one of its taps)
 *    freezes it at that moment: a tap of the same finish that arrives later with an earlier moment changes nothing by
 *    itself either - it is listed in `earlierElsewhere` too.
 */
final readonly class OnlineFinishRule
{
    // compete_flow.js UNDO_WINDOW_MS - "I tapped by mistake" is offered this long after a tap
    public const int UNDO_WINDOW_MS = OnlineAutoConfirmTiming::UNDO_WINDOW_MS;

    /**
     * @param list<string> $earlierElsewhere the taps the host should see: of another device than the finish's, earlier
     *                                       than it, which did not move it (by moment)
     * @param list<int> $continuedMomentsMs the moments of every tap of a finish "Keep puzzling" took back
     * @param list<int> $takenBackMomentsMs those and the moments of every tap of an undone finish: a result recorded by
     *                                      itself never stands on one of them (OnlineAutoConfirmation)
     * @param int $countingFinishes the finishes none of whose taps was undone - several taps of the participant (a
     *                              finish continued from counts, as a tap continued from always did)
     */
    private function __construct(
        public null|OnlineFinish $finish,
        public array $earlierElsewhere,
        public array $continuedMomentsMs,
        public array $takenBackMomentsMs,
        public int $countingFinishes,
    ) {
    }

    /**
     * @param list<OnlineFinishTap> $taps the run's taps (any order); with `fromMs` / `toMs` those outside are left out
     */
    public static function of(
        array $taps,
        bool $keepPuzzlingTakesBack,
        null|int $confirmedMomentMs = null,
        null|int $fromMs = null,
        null|int $toMs = null,
    ): self {
        $taps = array_values(array_filter(
            $taps,
            static fn (OnlineFinishTap $tap): bool => ($fromMs === null || $tap->momentMs >= $fromMs) && ($toMs === null || $tap->momentMs <= $toMs),
        ));
        usort($taps, static fn (OnlineFinishTap $a, OnlineFinishTap $b): int => [$a->momentMs, $a->eventId] <=> [$b->momentMs, $b->eventId]);

        /** @var list<list<OnlineFinishTap>> $groups */
        $groups = [];

        foreach ($taps as $tap) {
            $last = count($groups) - 1;

            if ($last >= 0 && self::joins($groups[$last], $tap)) {
                $groups[$last][] = $tap;
            } else {
                $groups[] = [$tap];
            }
        }

        $countingFinishes = 0;
        $continuedMoments = [];
        $takenBackMoments = [];
        $live = [];

        foreach ($groups as $group) {
            $undone = array_any($group, static fn (OnlineFinishTap $tap): bool => $tap->undone);
            $continued = array_any($group, static fn (OnlineFinishTap $tap): bool => $tap->continued);

            if ($undone || $continued) {
                foreach ($group as $tap) {
                    $takenBackMoments[] = $tap->momentMs;
                }
            }

            if ($undone) {
                continue;
            }

            $countingFinishes++;

            if ($continued) {
                foreach ($group as $tap) {
                    $continuedMoments[] = $tap->momentMs;
                }

                if ($keepPuzzlingTakesBack) {
                    continue;
                }
            }

            $live[] = ['taps' => $group, 'continued' => $continued, 'arrival' => self::arrival($group)];
        }

        // By arrival - a tap not there yet comes after every tap that is; then by moment
        usort($live, static fn (array $a, array $b): int => [$a['arrival'] ?? PHP_INT_MAX, $a['taps'][0]->momentMs, $a['taps'][0]->eventId]
            <=> [$b['arrival'] ?? PHP_INT_MAX, $b['taps'][0]->momentMs, $b['taps'][0]->eventId]);

        $standing = null;
        $others = [];

        foreach ($live as $group) {
            if ($standing === null) {
                $standing = $group;

                continue;
            }

            $later = $group['taps'][0]->momentMs > $standing['taps'][0]->momentMs;

            if ($later && (self::shareDevice($group['taps'], $standing['taps']) || $standing['continued'])) {
                $standing = $group;
            } else {
                $others[] = $group;
            }
        }

        // A result confirmed from one of the standing finish's taps: it stands at that moment
        $frozenTap = null;

        if ($confirmedMomentMs !== null && $standing !== null && $standing['continued'] === false) {
            foreach ($standing['taps'] as $tap) {
                if ($tap->momentMs === $confirmedMomentMs) {
                    $frozenTap = $tap;

                    break;
                }
            }
        }

        if ($standing === null) {
            return new self(null, [], $continuedMoments, $takenBackMoments, $countingFinishes);
        }

        $first = $frozenTap ?? $standing['taps'][0];
        $earlier = [];

        foreach ($others as $other) {
            if ($other['taps'][0]->momentMs < $first->momentMs && self::shareDevice($other['taps'], $standing['taps']) === false) {
                $earlier[] = $other['taps'][0];
            }
        }

        if ($frozenTap !== null) {
            foreach ($standing['taps'] as $tap) {
                if ($tap->momentMs < $frozenTap->momentMs && $tap->deviceId !== $frozenTap->deviceId) {
                    $earlier[] = $tap;
                }
            }
        }

        usort($earlier, static fn (OnlineFinishTap $a, OnlineFinishTap $b): int => [$a->momentMs, $a->eventId] <=> [$b->momentMs, $b->eventId]);
        $lastMomentMs = $first->momentMs;

        foreach ($standing['taps'] as $tap) {
            $lastMomentMs = max($lastMomentMs, $tap->momentMs);
        }

        return new self(
            finish: new OnlineFinish(
                eventId: $first->eventId,
                deviceId: $first->deviceId,
                momentMs: $first->momentMs,
                lastMomentMs: $lastMomentMs,
                tapIds: array_map(static fn (OnlineFinishTap $tap): string => $tap->eventId, $standing['taps']),
                continued: $standing['continued'],
            ),
            earlierElsewhere: array_map(static fn (OnlineFinishTap $tap): string => $tap->eventId, $earlier),
            continuedMomentsMs: $continuedMoments,
            takenBackMomentsMs: $takenBackMoments,
            countingFinishes: $countingFinishes,
        );
    }

    /**
     * The taps of a run from the entry's stored events (`finish.button`, and the `finish.button.undone` /
     * `finish.button.continued` naming one of them by `{eventId}` - from whichever device)
     *
     * @param list<array{id: string, type: string, device_id: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>, ...}> $events
     * @return list<OnlineFinishTap>
     */
    public static function tapsFromEvents(array $events): array
    {
        $undone = [];
        $continued = [];
        $takenBackAt = [];

        foreach ($events as $event) {
            $tapId = $event['payload']['eventId'] ?? null;

            if (!is_string($tapId)) {
                continue;
            }

            $tapId = strtolower($tapId);

            if ($event['type'] === OnlineEventType::FinishButtonUndone->value) {
                $undone[$tapId] = true;
            } elseif ($event['type'] === OnlineEventType::FinishButtonContinued->value) {
                $continued[$tapId] = true;
            } else {
                continue;
            }

            $takenBackAt[$tapId] = min($takenBackAt[$tapId] ?? PHP_INT_MAX, $event['client_ms']);
        }

        $taps = [];

        foreach ($events as $event) {
            if ($event['type'] !== OnlineEventType::FinishButton->value) {
                continue;
            }

            $id = strtolower($event['id']);
            $taps[] = new OnlineFinishTap(
                eventId: $id,
                deviceId: $event['device_id'],
                momentMs: $event['client_ms'],
                arrivalMs: $event['received_at_ms'],
                undone: isset($undone[$id]),
                continued: isset($continued[$id]),
                takenBackAtMs: $takenBackAt[$id] ?? null,
            );
        }

        return $taps;
    }

    /**
     * @param list<OnlineFinishTap> $group
     */
    private static function joins(array $group, OnlineFinishTap $tap): bool
    {
        if ($tap->momentMs - $group[0]->momentMs > self::UNDO_WINDOW_MS) {
            return false;
        }

        // Made after the finish was taken back (undo or "Keep puzzling" on either device): a finish of its own
        if (array_any($group, static fn (OnlineFinishTap $member): bool => $member->takenBackAtMs !== null && $tap->momentMs >= $member->takenBackAtMs)) {
            return false;
        }

        return array_any($group, static fn (OnlineFinishTap $member): bool => $member->deviceId === $tap->deviceId) === false;
    }

    /**
     * When the finish reached the server: its first tap there - null while none is
     *
     * @param list<OnlineFinishTap> $group
     */
    private static function arrival(array $group): null|int
    {
        $arrivals = array_values(array_filter(array_map(static fn (OnlineFinishTap $tap): null|int => $tap->arrivalMs, $group), static fn (null|int $arrival): bool => $arrival !== null));

        return $arrivals === [] ? null : min($arrivals);
    }

    /**
     * @param list<OnlineFinishTap> $a
     * @param list<OnlineFinishTap> $b
     */
    private static function shareDevice(array $a, array $b): bool
    {
        $devices = array_fill_keys(array_map(static fn (OnlineFinishTap $tap): string => $tap->deviceId, $a), true);

        return array_any($b, static fn (OnlineFinishTap $tap): bool => isset($devices[$tap->deviceId]));
    }
}
