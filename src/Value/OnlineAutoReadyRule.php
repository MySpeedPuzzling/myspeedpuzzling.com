<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who holds an entry after a `device.ready` the page sent by itself (`auto` without `takeover`, ready-step.md) - one rule
 * for the server (RecordOnlineEntryEventsHandler, under the entry's row lock) and the review's replay
 * (OnlineReviewAssessment::devicesOfTheRun()):
 * - an entry nobody holds, or this device's own: it takes it;
 * - another device holds it: it never takes it - the first device recorded keeps it, the other phone of a pair/team (or
 *   the person's other device) follows. Only a person's tap ("I'm ready", "Use this device instead") takes it;
 * - except the race of two phones before the start: one that says its camera is on takes the entry from a holder whose
 *   own last ready came by itself without the camera - so of two pages ready at once the one that films competes.
 *   Never once the run started: nobody's place is taken mid-solve.
 */
final readonly class OnlineAutoReadyRule
{
    /**
     * @param array<string, mixed> $payload a `device.ready`'s data
     */
    public static function isAutomatic(array $payload): bool
    {
        return ($payload['auto'] ?? false) === true && ($payload['takeover'] ?? false) !== true;
    }

    /**
     * @param array<string, mixed> $payload the automatic ready (isAutomatic())
     * @param null|array<string, mixed> $holderPayload the last ready of the device holding the entry - null: unknown
     * @param bool $beforeStart the ready's moment is before the start of the round's current run (or no start yet)
     */
    public static function takesTheEntry(null|string $holder, string $deviceId, array $payload, null|array $holderPayload, bool $beforeStart): bool
    {
        if ($holder === null || $holder === $deviceId) {
            return true;
        }

        return $beforeStart
            && self::cameraIs($payload, true)
            && $holderPayload !== null
            && self::isAutomatic($holderPayload)
            && self::cameraIs($holderPayload, false);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function cameraIs(array $payload, bool $on): bool
    {
        $camera = $payload['camera'] ?? null;

        return is_array($camera) && ($camera['ok'] ?? null) === $on;
    }
}
