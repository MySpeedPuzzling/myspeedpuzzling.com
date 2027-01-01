<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineEntryDevice;
use SpeedPuzzling\Web\Entity\OnlineEntryEvent;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\OnlineEntryEventNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineEntryMediaNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineParticipantNotEntered;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotOnline;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Message\PlanOnlineTimelapseRender;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Message\RecordOnlineEntryEvents;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Message\VerifyOnlineMedia;
use SpeedPuzzling\Web\Query\GetLatestOnlineEntryEventMoment;
use SpeedPuzzling\Web\Query\GetOnlineEntryUsage;
use SpeedPuzzling\Web\Query\OnlineCallsAnswers;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryDeviceRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryEventRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlinePairingCodeRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\RecordedOnlineEntryEvents;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEntryLiveSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEntryResolver;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineAutoReadyRule;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineDevicePairs;
use SpeedPuzzling\Web\Value\OnlineEntryQuota;
use SpeedPuzzling\Web\Value\OnlineEventInput;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A batch of a participant's phone's events (docs/features/online-competitions/README.md §5.6, contract §6):
 * - each event is read first (OnlineEventInput: `unknown_type`, `invalid_fields`); an id stored before is acknowledged
 *   again and nothing else happens (idempotent - the phone sends until it hears an ack);
 * - the rest are stored on the participant's online entry in the event's round - any round of the competition with
 *   online timing (late reports of a finished round still land on it) - created on the first contact; a round of
 *   another competition or without online timing is `wrong_round`, a round the participant is not entered in
 *   `not_entered`; a `media.uploaded` naming no media of this participant is `invalid_fields`; an entry holding
 *   OnlineEntryQuota::MAX_EVENTS_PER_ENTRY events takes no more (`too_many_events`);
 * - every stored event keeps the server's receive time - how late it came is the review's business;
 * - side effects, in the order the events happened on the phone's clock (not the order they came in):
 *   `device.ready` → the entry's ready moment, active device and clock quality - unless an older ready arrived late; with
 *   two devices **paired with a code** (venue.md §4, OnlineDevicePairs - the server's record decides, the page's own
 *   `paired` is never believed) the device's row (OnlineEntryDevice) and its `roles` - a device without the camera role
 *   never takes the entry (activeDeviceId stays the camera device), a device taking the camera or the sound takes it
 *   from the others; a device that is not paired takes the entry with every ready, exactly as it always did - except a
 *   ready the page sent by itself (`auto`, ready-step.md), which takes it from another device that holds it only as
 *   OnlineAutoReadyRule says (before the start, its camera on against a holder ready by itself without one);
 *   `device.unpaired` ("Use only this device") → the codes that paired the device with others are gone
 *   (OnlineDevicePairs), up to its moment: devices paired again later stay so; the rows of who filmed stay for the review;
 *   `timeup.pieces` → the reported pieces and measure (the round's when none is named) - the latest report of the
 *   round's current run wins (a run is one start of the round clock: a report from before its start belongs to a run
 *   that was reset, and is stored without changing the entry);
 *   `media.uploaded` → the media's upload moment and manifest, then VerifyOnlineMedia after the commit;
 *   `finish.button` / `timeup.pieces` in a round that confirms automatically (join-link.md §3.2) → AutoConfirmOnlineFinish
 *   after the commit, delayed past the tap's undo window (OnlineAutoConfirmTiming::DELAY_MS) - once per entry and batch;
 *   its handler decides everything again under the participants lock;
 *   `consent.given` that takes back being seen while puzzling (call-while-puzzling.md) → the event's pages read the people again.
 *
 * - every device of a pairing is marked seen with its batch; an entry with such devices, or of a pair/team, whose finish,
 *   pieces at time-up or roles changed is named in the answer (`signalEntries`) - the controller tells its other devices after the commit; a round whose live
 *   board a stored finish event moved is named too (`boardRounds`, OnlineBoardSignal)
 *   (OnlineEntryLiveSignal).
 *
 * Two requests storing the same new event at the same time: the later commit fails on the primary key, the controller
 * answers a retryable error, and the phone is acknowledged when it sends again. Nothing of the participants lock: the
 * entry's own rows only - a batch with a `device.ready` locks the online entry's row first (OnlineEntryRepository::
 * lockForUpdate()), so two devices' readies at the same moment are decided one after the other.
 */
#[AsMessageHandler]
readonly final class RecordOnlineEntryEventsHandler
{
    public function __construct(
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private OnlineEntryResolver $onlineEntryResolver,
        private OnlineEntryEventRepository $onlineEntryEventRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineEntryMediaRepository $onlineEntryMediaRepository,
        private OnlineEntryDeviceRepository $onlineEntryDeviceRepository,
        private OnlinePairingCodeRepository $onlinePairingCodeRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private GetLatestOnlineEntryEventMoment $getLatestOnlineEntryEventMoment,
        private GetOnlineEntryUsage $getOnlineEntryUsage,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private OnlineTimelapseSettings $onlineTimelapseSettings,
        private OnlinePeopleDirectory $onlinePeopleDirectory,
    ) {
    }

    public function __invoke(RecordOnlineEntryEvents $message): RecordedOnlineEntryEvents
    {
        $participant = $this->competitionParticipantRepository->get($message->participantId);
        $receivedAtMs = RoundClock::milliseconds($this->clock->now());

        $acks = [];
        $refused = [];
        /** @var array<string, OnlineEventInput> $inputs lower-case id => the event, the first copy of an id */
        $inputs = [];

        foreach ($message->events as $event) {
            $input = OnlineEventInput::read($event, $message->roundId);

            if (is_array($input)) {
                $refused[] = $input;
            } elseif (isset($inputs[$input->id]) === false) {
                $inputs[$input->id] = $input;
            }
        }

        $storedBefore = array_flip($this->onlineEntryEventRepository->existingIds(array_keys($inputs)));
        $new = [];

        foreach ($inputs as $id => $input) {
            if (isset($storedBefore[$id])) {
                $acks[] = $id;
            } else {
                $new[] = $input;
            }
        }

        // The phone's order of things, whatever order they arrived in
        usort($new, static fn (OnlineEventInput $a, OnlineEventInput $b): int => $a->clientMs <=> $b->clientMs);

        /** @var array<string, OnlineEntry|string> $entries round id => the online entry, or why its events are refused */
        $entries = [];
        /** @var array<string, null|int> $latestTimeUpMs online entry id => the latest time-up report's moment */
        $latestTimeUpMs = [];
        /** @var array<string, list<array{int, int}>> $voidedPieces online entry id => [from, to] moments of stops taken back in this batch */
        $voidedPieces = [];
        /** @var array<string, int> $eventCounts online entry id => its events, stored before and now */
        $eventCounts = [];
        $activeDeviceChanged = false;
        /** @var array<string, true> $boardRounds round id => a stored event moved its live board */
        $boardRounds = [];
        /** @var array<string, null|OnlineRound> $onlineRounds round id => its online timing (automatic confirmation) */
        $onlineRounds = [];
        $onlineRound = function (OnlineEntry $onlineEntry) use (&$onlineRounds): null|OnlineRound {
            $roundId = $onlineEntry->entry->round->id->toString();

            if (array_key_exists($roundId, $onlineRounds) === false) {
                $onlineRounds[$roundId] = $this->onlineRoundRepository->ofRound($roundId);
            }

            return $onlineRounds[$roundId];
        };
        /** @var array<string, true> $takenBackQueued round id => an undo or "Keep puzzling" of this batch queued one */
        $takenBackQueued = [];
        /** @var array<string, true> $timelapsePlanned online entry id => its time-lapse video is planned by this batch */
        $timelapsePlanned = [];
        /** @var array<string, true> $autoConfirmQueued round id => an AutoConfirmOnlineFinish is queued by this batch */
        $autoConfirmQueued = [];
        /** @var array<string, list<OnlineEntryDevice>> $devices online entry id => its devices in a pairing */
        $devices = [];
        /** @var array<string, OnlineEntry> $signalled online entry id => its finish or devices changed in this batch */
        $signalled = [];
        /** @var null|OnlineDevicePairs $pairs the devices paired for this link - read with the first `device.ready` */
        $pairs = null;
        /** @var array<string, true> $unpaired online entry id => its devices were told apart in this batch */
        $unpaired = [];
        $now = $this->clock->now();
        $takenOffThePages = false;

        /** @var array<string, true> $readyRounds round id => a `device.ready` of this batch is for it */
        $readyRounds = [];

        foreach ($new as $input) {
            if ($input->type === OnlineEventType::DeviceReady) {
                $readyRounds[$input->roundId] = true;
            }
        }

        foreach ($new as $input) {
            if (array_key_exists($input->roundId, $entries) === false) {
                $entries[$input->roundId] = $this->onlineEntryOf($participant, $input->roundId);

                // Who holds the entry is decided one batch after the other (two phones of a pair ready at the same
                // moment, OnlineAutoReadyRule) - locked before anything of it changes
                if ($entries[$input->roundId] instanceof OnlineEntry && isset($readyRounds[$input->roundId])) {
                    $this->onlineEntryRepository->lockForUpdate($entries[$input->roundId]);
                    // ... and stamped once the lock is held: the order of the stamps is the order the batches were
                    // decided in (the review replays the readies by it - OnlineReviewAssessment::replayReadies())
                    $receivedAtMs = max($receivedAtMs, RoundClock::milliseconds($this->clock->now()));
                }
            }

            $onlineEntry = $entries[$input->roundId];

            if (is_string($onlineEntry)) {
                $refused[] = ['id' => $input->id, 'reason' => $onlineEntry];

                continue;
            }

            $entryId = $onlineEntry->id->toString();
            $eventCounts[$entryId] ??= $this->getOnlineEntryUsage->eventCount($entryId);

            if ($eventCounts[$entryId] >= OnlineEntryQuota::MAX_EVENTS_PER_ENTRY + ($input->type === OnlineEventType::ConsentGiven ? OnlineEntryQuota::MORE_CONSENTS : 0)) {
                $refused[] = ['id' => $input->id, 'reason' => 'too_many_events'];

                continue;
            }

            $media = null;

            if ($input->type === OnlineEventType::MediaUploaded) {
                $media = $this->participantsMedia($participant, $onlineEntry, $input->mediaId());

                // A manifest pointing past the object's signed size is no upload of ours (the time-lapse worker reads by it)
                if ($media === null || $input->manifestFitsIn($media->declaredBytes) === false) {
                    $refused[] = ['id' => $input->id, 'reason' => OnlineEventInput::INVALID_FIELDS];

                    continue;
                }
            }

            $this->onlineEntryEventRepository->save(new OnlineEntryEvent(
                id: Uuid::fromString($input->id),
                onlineEntry: $onlineEntry,
                deviceId: $message->deviceId,
                type: $input->type,
                clientMs: $input->clientMs,
                perfMs: $input->perfMs,
                offsetMs: $input->offsetMs,
                rttMs: $input->rttMs,
                receivedAtMs: $receivedAtMs,
                payload: $input->data,
            ));
            $acks[] = $input->id;
            $eventCounts[$entryId]++;
            $devices[$entryId] ??= $this->onlineEntryDeviceRepository->ofOnlineEntry($entryId);

            if ($input->type === OnlineEventType::DeviceReady) {
                $pairs ??= $this->onlinePairingCodeRepository->pairsOf($participant);
                $inPairing = $pairs->admits($message->deviceId, array_map(static fn (OnlineEntryDevice $device): string => $device->deviceId, $devices[$entryId]));
                // What the device is for - of a device of a pairing only; one of before two devices films and has Done
                $roles = $inPairing ? $input->roles() ?? ['camera' => true, 'controls' => true, 'sound' => false] : null;

                if ($roles !== null) {
                    $devices[$entryId] = $this->withFilmingPartner($onlineEntry, $message->deviceId, $devices[$entryId], $pairs, $now);
                }

                $hasRow = array_any($devices[$entryId], static fn (OnlineEntryDevice $device): bool => $device->deviceId === $message->deviceId);
                // Says it is one of two while no code pairs it with anybody: let go while it was offline (or never paired) -
                // whatever it says it is, it never takes the entry from the device that holds it; only a choice of the
                // person does ("Use this device instead", `takeover`)
                $letGo = $input->paired() && !$input->takesOver() && $pairs->partnersOf($message->deviceId) === [];
                $heldElsewhere = $onlineEntry->activeDeviceId !== null && $onlineEntry->activeDeviceId !== $message->deviceId;

                // ... from another device that holds it - its own ready (a newer clock) and an entry nobody holds go on as before
                $keptFromIt = $heldElsewhere && $letGo;

                // ... nor does a ready the page sent by itself (ready-step.md, OnlineAutoReadyRule): the first device of a
                // pair/team recorded holds the entry, the other phone follows - the entry's row is locked, so of two such
                // readies at once one is taken after the other; before the start one with the camera on takes it from a
                // holder that got ready by itself without it. A person's tap ("I'm ready", "Use this device instead")
                // still takes it. "Before the start" by both clocks: the phone's alone could be a clock never synced, seconds
                // behind - its ready arriving after GO would take the entry from the one solving
                if ($heldElsewhere && !$keptFromIt && $input->isAutomaticReady() && !$input->takesOver()) {
                    $runStartedAtMs = RoundClock::fromRound($onlineEntry->entry->round, $now)->startedAtMs;
                    $holder = (string) $onlineEntry->activeDeviceId;
                    $keptFromIt = !OnlineAutoReadyRule::takesTheEntry(
                        $holder,
                        $message->deviceId,
                        $input->data,
                        $this->onlineEntryEventRepository->lastReadyOf($entryId, $holder),
                        $runStartedAtMs === null || ($input->clientMs < $runStartedAtMs && $receivedAtMs < $runStartedAtMs),
                    );
                }

                if (!$keptFromIt && $this->applyReady($onlineEntry, $input, $message->deviceId, $devices[$entryId], $roles)) {
                    $activeDeviceChanged = true;
                }

                $alone = ['camera' => true, 'controls' => true, 'sound' => $input->roles()['sound'] ?? false];

                if ($roles !== null || $hasRow) {
                    // Of a pairing that ended ("Use only this device"): its row says what a device alone is - the next device
                    // paired with it must not find one that does not film
                    $devices[$entryId] = $this->applyRoles($onlineEntry, $input, $message->deviceId, $devices[$entryId], $roles ?? $alone, $now);
                    $signalled[$entryId] = $onlineEntry;
                }
            }

            if ($input->type === OnlineEventType::DeviceUnpaired) {
                $pairs = $this->unpair($participant, $message->deviceId, $pairs ?? $this->onlinePairingCodeRepository->pairsOf($participant), $input->clientMs);
                $signalled[$entryId] = $onlineEntry;
                $unpaired[$entryId] = true;
            }

            // The entry's other devices fetch their state: a Done, its undo, "Keep puzzling" - and "I have not finished" with its
            // undo (extra-time.md), so every device of the entry asks for the pieces while one stands
            if (in_array($input->type, [OnlineEventType::FinishButton, OnlineEventType::FinishButtonUndone, OnlineEventType::FinishButtonContinued, OnlineEventType::TimeUpStopped, OnlineEventType::TimeUpStoppedUndone], true)) {
                $signalled[$entryId] = $onlineEntry;
            }

            // The live board moves (venue-parts.md §2): a Done, its undo, "Keep puzzling", the pieces at time-up
            if (in_array($input->type, [OnlineEventType::FinishButton, OnlineEventType::FinishButtonUndone, OnlineEventType::FinishButtonContinued, OnlineEventType::TimeUpPieces], true)) {
                $boardRounds[$input->roundId] = true;

                // ... and the partners' phones of a pair/team say what their one phone recorded
                if ($onlineEntry->entry->team !== null) {
                    $signalled[$entryId] = $onlineEntry;
                }
            }

            // The finish of an automatic result was taken back - the result goes too (OnlineAutoConfirmation), at once
            if (
                ($input->type === OnlineEventType::FinishButtonUndone || $input->type === OnlineEventType::FinishButtonContinued)
                && !isset($takenBackQueued[$input->roundId])
                && ($onlineEntry->autoConfirmedAt !== null || $onlineRound($onlineEntry)?->confirmsAutomatically() === true)
            ) {
                $takenBackQueued[$input->roundId] = true;
                $this->messageBus->dispatch(self::autoConfirm($participant, $onlineEntry), [new DispatchAfterCurrentBusStamp()]);
            }

            foreach ($devices[$entryId] as $device) {
                if ($device->deviceId === $message->deviceId) {
                    $device->seen($now);
                }
            }

            if (
                $input->type === OnlineEventType::TimeUpPieces
                && $this->isInCurrentRun($onlineEntry, $input->clientMs)
                && self::isVoided($voidedPieces[$entryId] ?? [], $input->clientMs) === false
            ) {
                if (array_key_exists($entryId, $latestTimeUpMs) === false) {
                    $latestTimeUpMs[$entryId] = $this->getLatestOnlineEntryEventMoment->of($entryId, OnlineEventType::TimeUpPieces);
                }

                if ($latestTimeUpMs[$entryId] === null || $input->clientMs >= $latestTimeUpMs[$entryId]) {
                    $latestTimeUpMs[$entryId] = $input->clientMs;
                    $this->applyTimeUp($onlineEntry, $input);
                }
            }

            // "I have not finished" taken back (extra-time.md): the pieces reported from that stop on go with it - neither
            // the automatic confirmation nor the ranking may count them, and a later Finished is the puzzler's word
            if ($input->type === OnlineEventType::TimeUpStoppedUndone && $this->isInCurrentRun($onlineEntry, $input->clientMs)) {
                $stopMs = $this->stopMomentOf($onlineEntry, $input->data['eventId'] ?? null);

                if ($stopMs !== null) {
                    $voidedPieces[$entryId][] = [$stopMs, $input->clientMs];

                    if (array_key_exists($entryId, $latestTimeUpMs) === false) {
                        $latestTimeUpMs[$entryId] = $this->getLatestOnlineEntryEventMoment->of($entryId, OnlineEventType::TimeUpPieces);
                    }

                    if ($onlineEntry->reportedPieces !== null && $latestTimeUpMs[$entryId] !== null && $latestTimeUpMs[$entryId] >= $stopMs) {
                        $onlineEntry->reportedPieces = null;
                        $onlineEntry->reportedMeasure = null;
                        $boardRounds[$input->roundId] = true;
                        $signalled[$entryId] = $onlineEntry;
                    }
                }
            }

            if (
                ($input->type === OnlineEventType::FinishButton || $input->type === OnlineEventType::TimeUpPieces)
                && !isset($autoConfirmQueued[$input->roundId])
            ) {
                if ($onlineRound($onlineEntry)?->confirmsAutomatically() === true) {
                    $autoConfirmQueued[$input->roundId] = true;
                    $this->messageBus->dispatch(
                        self::autoConfirm($participant, $onlineEntry),
                        [new DelayStamp(OnlineAutoConfirmTiming::DELAY_MS), new DispatchAfterCurrentBusStamp()],
                    );
                }
            }

            // The time-lapse video 3 minutes after Done or the pieces at time-up, unless its last chunk came first
            // (venue.md §5) - the planner decides then, from what the run looks like at that moment
            if (
                ($input->type === OnlineEventType::FinishButton || $input->type === OnlineEventType::TimeUpPieces)
                && !isset($timelapsePlanned[$entryId])
                && $onlineEntry->entry->participant->wantsOnlineTimelapse()
                && $this->onlineTimelapseSettings->isOn()
            ) {
                $runStartedAtMs = RoundClock::fromRound($onlineEntry->entry->round, $now)->startedAtMs;

                if ($runStartedAtMs !== null && $input->clientMs >= $runStartedAtMs) {
                    $timelapsePlanned[$entryId] = true;
                    $this->messageBus->dispatch(
                        new PlanOnlineTimelapseRender($entryId, $runStartedAtMs),
                        [new DelayStamp(PlanOnlineTimelapseRenderHandler::AFTER_DONE_MS), new DispatchAfterCurrentBusStamp()],
                    );
                }
            }

            // "Only the hosts" after a yes: every page that shows this camera while people puzzle drops it now. A yes, and a no of
            // somebody nobody was shown, wait for the pages' own next read - 150 answers would make 150 pages read 150 times
            if ($input->seenWhilePuzzling() === false && $takenOffThePages === false && $this->isSeenWhilePuzzling($participant, $input->roundId)) {
                $takenOffThePages = true;
                $this->messageBus->dispatch(
                    new SignalOnlineEventPeopleChanged($participant->competition->id->toString(), camerasToo: false),
                    [new DispatchAfterCurrentBusStamp()],
                );
            }

            if ($media !== null) {
                $media->markUploaded($input->clientMs, $input->manifest());
                // After the commit: the HEAD must find the row as stored
                $this->messageBus->dispatch(new VerifyOnlineMedia($media->id->toString()), [new DispatchAfterCurrentBusStamp()]);
            }
        }

        $signalEntries = [];

        foreach ($signalled as $entryId => $onlineEntry) {
            // One person's device alone hears of its own taps - only an entry with devices in a pairing or of a team is told
            if ($onlineEntry->entry->team !== null || ($devices[$entryId] ?? []) !== [] || isset($unpaired[$entryId])) {
                $signalEntries[] = OnlineEntryLiveSignal::keyOf($onlineEntry->entry);
            }
        }

        return new RecordedOnlineEntryEvents(
            acks: $acks,
            refused: $refused,
            activeDeviceChanged: $activeDeviceChanged,
            signalEntries: array_values(array_unique($signalEntries)),
            boardRounds: array_map(strval(...), array_keys($boardRounds)),
        );
    }

    /**
     * As the pages were told last (the shared answer of the event's people)
     */
    private function isSeenWhilePuzzling(CompetitionParticipant $participant, string $roundId): bool
    {
        $id = strtolower($participant->id->toString());
        $people = $this->onlinePeopleDirectory->of($participant->competition->id->toString())['people'];

        return array_any($people, static fn (array $row): bool => $row['id'] === $id && OnlineCallsAnswers::isShown($row, $roundId));
    }

    /**
     * For the entry's holder - in a pair/team round its captain, whichever member's phone tapped: the team's one entry, one
     * confirmation (join-link.md §3.3)
     */
    private static function autoConfirm(CompetitionParticipant $participant, OnlineEntry $onlineEntry): AutoConfirmOnlineFinish
    {
        return new AutoConfirmOnlineFinish(
            competitionId: $participant->competition->id->toString(),
            roundId: $onlineEntry->entry->round->id->toString(),
            participantId: $onlineEntry->entry->participant->id->toString(),
        );
    }

    /**
     * @return OnlineEntry|string the entry, or the reason to refuse the round's events
     */
    private function onlineEntryOf(CompetitionParticipant $participant, string $roundId): OnlineEntry|string
    {
        try {
            return $this->onlineEntryResolver->resolve($participant, $roundId);
        } catch (OnlineRoundNotOnline) {
            return 'wrong_round';
        } catch (OnlineParticipantNotEntered) {
            return 'not_entered';
        }
    }

    /**
     * The participant's own media - or, in a pair/team round, the team's online entry's, whichever member's phone made
     * them (join-link.md §3.3)
     */
    private function participantsMedia(CompetitionParticipant $participant, OnlineEntry $onlineEntry, null|string $mediaId): null|OnlineEntryMedia
    {
        if ($mediaId === null) {
            return null;
        }

        try {
            $media = $this->onlineEntryMediaRepository->get($mediaId);
        } catch (OnlineEntryMediaNotFound) {
            return null;
        }

        return $media->onlineEntry->entry->participant->id->equals($participant->id) || $media->onlineEntry->id->equals($onlineEntry->id) ? $media : null;
    }

    /**
     * The device that said it is ready holds the entry - the latest ready on the phones' clock wins. Only a device with
     * the camera role (no roles: a device in no pairing, as before two devices): a device of a pairing that is only the
     * Done button never takes it (venue.md §4) - and one that holds it and gives the camera up lets it go.
     *
     * @param list<OnlineEntryDevice> $devices the entry's devices in a pairing
     * @param null|array{camera: bool, controls: bool, sound: bool} $roles null: the device is in no pairing
     * @return bool whether another device holds it now
     */
    private function applyReady(OnlineEntry $onlineEntry, OnlineEventInput $input, string $deviceId, array $devices, null|array $roles): bool
    {
        if ($roles !== null && $roles['camera'] === false) {
            // A round that films nothing (the simple timer): the Done button alone is ready - with a camera round the device
            // that films is (the page refuses a ready without one)
            if (
                $onlineEntry->readyAt === null
                && $this->onlineRoundRepository->ofRound($onlineEntry->entry->round->id->toString())?->cameraMode === OnlineCameraMode::None
            ) {
                $onlineEntry->readyAt = new DateTimeImmutable('@' . intdiv($input->clientMs, 1000));
                $onlineEntry->clockOffsetMs = $input->offsetMs;
                $onlineEntry->clockRttMs = $input->rttMs;
            }

            if ($onlineEntry->activeDeviceId === $deviceId) {
                $onlineEntry->activeDeviceId = null;

                return true;
            }

            return false;
        }

        $readyAt = new DateTimeImmutable('@' . intdiv($input->clientMs, 1000));

        if ($onlineEntry->readyAt !== null && $readyAt < $onlineEntry->readyAt) {
            return false;
        }

        $changed = $onlineEntry->activeDeviceId !== $deviceId;

        $onlineEntry->readyAt = $readyAt;
        $onlineEntry->activeDeviceId = $deviceId;
        $onlineEntry->clockOffsetMs = $input->offsetMs;
        $onlineEntry->clockRttMs = $input->rttMs;

        // One camera per entry: the others of a pairing lose it
        foreach ($devices as $device) {
            if ($device->deviceId !== $deviceId) {
                $device->loseCamera();
            }
        }

        return $changed;
    }

    /**
     * The device holding the entry was ready before it was paired: it gets its row with its partner's first ready - it
     * may never be heard of again (a dead phone), and the two are one pairing all the same
     *
     * @param list<OnlineEntryDevice> $devices
     * @return list<OnlineEntryDevice> the entry's devices now
     */
    private function withFilmingPartner(OnlineEntry $onlineEntry, string $deviceId, array $devices, OnlineDevicePairs $pairs, DateTimeImmutable $now): array
    {
        $holder = $onlineEntry->activeDeviceId;

        if (
            $holder === null
            || in_array($holder, $pairs->partnersOf($deviceId), true) === false
            || array_any($devices, static fn (OnlineEntryDevice $device): bool => $device->deviceId === $holder)
        ) {
            return $devices;
        }

        $partner = new OnlineEntryDevice(Uuid::uuid7(), $onlineEntry, $holder, 0, $now);
        $partner->declareRoles(camera: true, controls: true, sound: false, atMs: 0);
        $this->onlineEntryDeviceRepository->save($partner);

        return [...$devices, $partner];
    }

    /**
     * A device of a pairing said what it is for (venue.md §4): its row, its roles - unless an older declaration arrived
     * late - and one sound device per entry (taking the sound takes it from the others). Its camera role follows who
     * holds the entry (applyReady() ran first).
     *
     * @param list<OnlineEntryDevice> $devices
     * @param array{camera: bool, controls: bool, sound: bool} $roles
     * @return list<OnlineEntryDevice> the entry's devices now
     */
    private function applyRoles(OnlineEntry $onlineEntry, OnlineEventInput $input, string $deviceId, array $devices, array $roles, DateTimeImmutable $now): array
    {
        $device = null;

        foreach ($devices as $known) {
            if ($known->deviceId === $deviceId) {
                $device = $known;
            }
        }

        if ($device === null) {
            $device = new OnlineEntryDevice(Uuid::uuid7(), $onlineEntry, $deviceId, $input->clientMs, $now);
            $this->onlineEntryDeviceRepository->save($device);
            $devices[] = $device;
        }

        $holdsCamera = $onlineEntry->activeDeviceId === $deviceId;

        if ($device->declareRoles($roles['camera'] && $holdsCamera, $roles['controls'], $roles['sound'], $input->clientMs) && $roles['sound']) {
            foreach ($devices as $other) {
                if ($other !== $device) {
                    $other->loseSound();
                }
            }
        }

        return $devices;
    }

    /**
     * "Use only this device": the codes that brought the device and its partners together are deleted - the ones used up to
     * the moment it was tapped (a tap told late never ends a pairing made after it).
     */
    private function unpair(CompetitionParticipant $participant, string $deviceId, OnlineDevicePairs $pairs, int $atMs): OnlineDevicePairs
    {
        $group = [$deviceId, ...$pairs->partnersOf($deviceId)];
        $ended = [];

        foreach ($this->onlinePairingCodeRepository->usedUntil($participant, new DateTimeImmutable('@' . intdiv($atMs, 1000))) as $code) {
            if (in_array($code->deviceId, $group, true)) {
                $ended[] = [$code->deviceId, $code->usedByDeviceId];
                $this->onlinePairingCodeRepository->delete($code);
            }
        }

        return new OnlineDevicePairs(array_values(array_filter($pairs->pairs, static fn (array $pair): bool => !in_array($pair, $ended, true))));
    }

    /**
     * The moment lies in the round's current run - from its start on (none before the first start or after a Reset)
     */
    private function isInCurrentRun(OnlineEntry $onlineEntry, int $momentMs): bool
    {
        $startedAtMs = RoundClock::fromRound($onlineEntry->entry->round, $this->clock->now())->startedAtMs;

        return $startedAtMs !== null && $momentMs >= $startedAtMs;
    }

    /**
     * The moment of the entry's `timeup.stopped` $eventId names - of this batch too (persisted, found by its id) - null:
     * no such stop of this entry
     */
    private function stopMomentOf(OnlineEntry $onlineEntry, mixed $eventId): null|int
    {
        if (is_string($eventId) === false) {
            return null;
        }

        try {
            $stop = $this->onlineEntryEventRepository->get($eventId);
        } catch (OnlineEntryEventNotFound) {
            return null;
        }

        return $stop->type === OnlineEventType::TimeUpStopped && $stop->onlineEntry->id->equals($onlineEntry->id) ? $stop->clientMs : null;
    }

    /**
     * @param list<array{int, int}> $windows from a stop to its undo
     */
    private static function isVoided(array $windows, int $momentMs): bool
    {
        return array_any($windows, static fn (array $window): bool => $momentMs >= $window[0] && $momentMs <= $window[1]);
    }

    private function applyTimeUp(OnlineEntry $onlineEntry, OnlineEventInput $input): void
    {
        $onlineEntry->reportedPieces = $input->pieces();
        $onlineEntry->reportedMeasure = $input->measure()
            ?? $this->onlineRoundRepository->ofRound($onlineEntry->entry->round->id->toString())?->unfinishedMeasure;
    }
}
