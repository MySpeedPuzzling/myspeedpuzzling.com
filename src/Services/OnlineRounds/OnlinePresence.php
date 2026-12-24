<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Value\OnlinePeopleSeen;
use SpeedPuzzling\Web\Value\OnlineVideoConnection;

/**
 * Who is there in an online round right now (docs/features/online-competitions/README.md §5.6 "Presence"): the last
 * heartbeat of every participant's phone - device, camera, detector, clock quality, visibility. Telemetry, never
 * application state: it lives in redis-state, never in Postgres, and expires on its own.
 *
 * The participant's presence is the device holding their entry (the last one that said "I'm ready" - any device while
 * none holds it). A beat of another device (a second phone or a laptop opened on the same link, one that has not
 * agreed to the photos) is kept apart and never overwrites it: the control room shows the holder's camera and
 * connection, and may say that another device is open.
 */
interface OnlinePresence
{
    public const int MAX_DEVICES = 4;
    // A page is gone once its last beat is older: a page beats every 15 s (round_state.js HEARTBEAT_MS, + the second its timer
    // and the request may take), so one that goes silent right before its next beat still has 45 s to come back
    public const int GONE_AFTER_MS = 62_000;

    /**
     * @param array<string, mixed> $data the heartbeat as the phone sent it (deviceId, visible, camera, detector, clock, outbox)
     * @param bool $holdsEntry the beating device holds the entry (or nobody does) - false: another device, kept apart
     */
    public function beat(string $roundId, string $participantId, array $data, int $nowMs, bool $holdsEntry = true): void;

    /**
     * @return array<string, array<string, mixed>> lower-case participant id => the last heartbeat of the device holding
     *                                             the entry, with `lastSeenMs`; plus `otherDevice` = another device's
     *                                             last beat ({deviceId, lastSeenMs}) when one beat since - alone when
     *                                             only another device beat
     */
    public function forRound(string $roundId): array;

    /**
     * When each device of an entry beat last, whichever holds the entry - what a paired page judges its partner's silence
     * by (venue.md §4). The last MAX_DEVICES devices only.
     *
     * @return array<string, int> device id => the moment of its last heartbeat
     */
    public function lastSeenOfDevices(string $roundId, string $participantId): array;

    /**
     * A page of the person's link beat on this device - whichever round of the event it shows now, also one they are not
     * entered in (no beat() then). What the lounge holds for a person (a camera, a voice - LiveVideoVoices) goes by this:
     * the page moves from round to round by itself, the person and their device stay. The last MAX_DEVICES devices only.
     *
     * `$connection`: the connection its camera is in the video hall with, kept beside it - a report of one device never
     * touches what another one said. Null says nothing new (what is known stays). Of one device the camera that went out
     * last counts: a late report of the one before, or of a second tab, is ignored while the newer one is still reported
     * (GONE_AFTER_MS). `sinceMs` is kept as `$nowMs` at the latest: a page whose clock was never synced can not keep the
     * next connection of its device out. `$cameraOff` (with no connection): the device says it sends no camera any more
     * (a simple timer's talking camera closed, A4) - its connection is forgotten at once.
     */
    public function seen(string $competitionId, string $participantId, string $deviceId, int $nowMs, null|OnlineVideoConnection $connection = null, bool $cameraOff = false): void;

    /**
     * The devices each of these people was seen() on (one round trip) - nobody without one. `sinceMs`: since when that
     * device beats without being gone (OnlineEventSigns::isGone() - a silence of ours is none of its), so a device that was
     * gone and came back is told from one that stayed. `connection`: the id its last connection to the video hall has there - null when it reported none.
     * `connectionAtMs`: when the device last reported that connection (a page reports it only while it sends a camera into
     * the hall, so an old one means the camera stopped going out - StageGuestRules) - null with no connection.
     *
     * @param list<string> $participantIds
     * @return array<string, array<string, array{sinceMs: int, lastMs: int, connection: null|string, connectionAtMs: null|int}>> lower-case participant id => by device id
     */
    public function devicesOfPeople(string $competitionId, array $participantIds): array;

    /**
     * When each of these people was seen() last, on whichever device, and the event's signs of life (one round trip). `gap`:
     * the last time they were gone (OnlineEventSigns::isGone() - never a silence of ours) and then one of their devices came
     * back - [the last beat before it, the first after it], null when that never happened since they are known:
     * devicesOfPeople() can not tell it, a device that came back forgets what it did before.
     *
     * @param list<string> $participantIds
     */
    public function lastSeenOfPeople(string $competitionId, array $participantIds): OnlinePeopleSeen;

    /**
     * A host's console read the guests of the event's studio - a sign that we work, for an event with one person's
     * heartbeats only (OnlineEventSigns::hostsLooked())
     */
    public function hostsLooked(string $competitionId, int $nowMs): void;
}
