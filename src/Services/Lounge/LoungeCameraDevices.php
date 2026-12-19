<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetOnlineCameraDevices;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Whose camera in the day's hall is another device's than the one that turned the lounge's camera on (venue-parts.md §4 "As
 * built: F2"): all devices of a person are in the hall under one video id, so the lounge would see that other device's
 * puzzle camera. A rule of reading, so nothing that failed to be written can leave it open (LoungeCameraTakenOver only
 * makes it quick). Of the person's entries of the day:
 * - **the round the camera was turned on in**: another device holds the entry = not shown, whether it is there or not;
 * - **another round of the day** (their page moves on to it by itself): only while that other device is here - an entry
 *   somebody set up on their laptop the evening before takes nothing from their phone. Presence that does not answer: not
 *   shown. ApiVideoTokenController notes the device before it gets the camera's key, so it is never too late.
 */
final readonly class LoungeCameraDevices
{
    public function __construct(
        private GetOnlineCameraDevices $getOnlineCameraDevices,
        private OnlinePresence $onlinePresence,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, array{round: null|string, device: null|string}> $cameras participant id => the round and the device
     *                                                                               its camera was turned on in / from
     * @return array<string, true> the participants whose camera is another device's
     */
    public function elsewhere(LoungeDay $day, array $cameras): array
    {
        $holders = $this->getOnlineCameraDevices->ofPeople(array_map(strval(...), array_keys($cameras)), $day->roundIds());
        $elsewhere = [];
        $ifHere = [];

        foreach ($cameras as $participantId => $camera) {
            foreach ($holders[$participantId] ?? [] as $roundId => $device) {
                if ($device === $camera['device']) {
                    continue;
                }

                if ($roundId === strtolower($camera['round'] ?? '')) {
                    $elsewhere[$participantId] = true;
                } else {
                    $ifHere[$participantId][] = $device;
                }
            }
        }

        $ifHere = array_diff_key($ifHere, $elsewhere);

        if ($ifHere === []) {
            return $elsewhere;
        }

        try {
            $seen = $this->onlinePresence->devicesOfPeople($day->competitionId, array_map(strval(...), array_keys($ifHere)));
        } catch (\Throwable) {
            return $elsewhere + array_fill_keys(array_keys($ifHere), true);
        }

        $nowMs = RoundClock::milliseconds($this->clock->now());

        foreach ($ifHere as $participantId => $devices) {
            foreach ($devices as $device) {
                $lastMs = $seen[$participantId][$device]['lastMs'] ?? null;

                if ($lastMs !== null && $nowMs - $lastMs <= OnlinePresence::GONE_AFTER_MS) {
                    $elsewhere[$participantId] = true;
                }
            }
        }

        return $elsewhere;
    }

    /**
     * Which of a person's connections in the hall is the lounge's camera: the one reported last by the device it was turned
     * on from (OnlinePresence::seen() - a report of another device of theirs never counts). Both devices carry one video id
     * and may both send a camera, so the pages show this connection only. Null: not reported (yet), or presence does not
     * answer - **nobody shows it then** (RealtimeKit; LiveKit lets one connection of an identity in).
     *
     * @param array<string, null|string> $deviceOf participant id => the device its camera was turned on from
     * @return array<string, null|string> the same participants
     */
    public function connectionsOf(LoungeDay $day, array $deviceOf): array
    {
        if ($deviceOf === []) {
            return [];
        }

        try {
            $seen = $this->onlinePresence->devicesOfPeople($day->competitionId, array_map(strval(...), array_keys($deviceOf)));
        } catch (\Throwable) {
            $seen = [];
        }

        $connections = [];

        foreach ($deviceOf as $participantId => $device) {
            $connections[$participantId] = $device === null ? null : ($seen[$participantId][$device]['connection'] ?? null);
        }

        return $connections;
    }
}
