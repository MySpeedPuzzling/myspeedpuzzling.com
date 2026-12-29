<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One participant of the control room's grid (`online_live`, docs/features/online-competitions/implementation-plan.md
 * WP 1.7): who they are, whether their phone made contact and said it is ready, the last heartbeat of the device
 * holding their entry (`presence` - null when none is known), another device open on the same link (`otherDevice`),
 * the last Finished tap not undone, the latest finish candidate of the run (Phase 2 - `candidate`, with how many the run
 * has), what they reported at time-up, the review, the latest periodic photo with a short-lived URL. Times are epoch
 * milliseconds on the server's clock.
 *
 * @phpstan-type Presence array{lastSeenMs: null|int, deviceId: null|string, visible: null|bool, camera: null|array{ok: null|bool, w: null|int, h: null|int, fps: null|float}, clock: null|array{offsetMs: null|float, rttMs: null|float}, outbox: null|array{events: null|int, media: null|int}, hosts: null|string, startReported: bool, startedAtMs: null|int, detector: null|array{ok: null|bool, fps: null|float, mode: null|string, state: null|string, inferenceMs: null|float, view: null|string}}
 */
readonly final class OnlineLiveParticipant implements \JsonSerializable
{
    /**
     * @param null|Presence $presence
     * @param list<string> $flags
     * @param null|array{deviceId: null|string, lastSeenMs: null|int, paired?: true} $otherDevice
     */
    public function __construct(
        public string $participantId,
        public string $entryId,
        public string $name,
        public null|string $country,
        // The phone made contact (an online entry exists), or a heartbeat is known
        public bool $seen,
        public null|int $readyAtMs,
        public null|string $activeDeviceId,
        // The round trip of the clock sample the phone was ready with
        public null|float $readyClockRttMs,
        public null|array $presence,
        public null|string $finishEventId,
        public null|int $finishMomentMs,
        public null|int $finishReceivedAtMs,
        public null|string $reportedMeasure,
        public null|int $reportedPieces,
        public string $review,
        public array $flags,
        public null|string $photoMediaId,
        public null|int $photoTakenMs,
        public null|string $photoUrl,
        // Another device beat on the same link (kept apart from the holder's presence) - its id and when it was seen;
        // `paired`, only then: the two were paired with a code (venue.md §4) - nothing unusual
        public null|array $otherDevice = null,
        public null|string $candidateEventId = null,
        public null|int $candidateMomentMs = null,
        public null|int $candidateReceivedAtMs = null,
        public int $candidates = 0,
        // How late the Done (else the pieces) came that now waits for a host (OnlineLateReport, venue.md §4) - null: it
        // came in time, somebody decided, or the round does not confirm by itself
        public null|int $waitsLateMs = null,
        // ... or has no pictures around it in a camera round (OnlineFinishPictures)
        public bool $waitsForPictures = false,
        // Confirmed, and a host removed the official result since
        public bool $resultRemoved = false,
        // ... and they finished again after it (OnlineReviewAssessment::isFinishAfterRemoval()) - a host decides
        public bool $waitsAfterRemoval = false,
        // The round solved in advance (venue-parts.md §7): `solving` as long as that clock runs, else `solved`
        public null|string $ahead = null,
        // The name of the earlier round their open page still stays with (README §5.4 "After a round")
        public null|string $staysOn = null,
        // Only in a round with extra time (extra-time.md): the "I have not finished" that stands, and whether it counts as
        // stopping at the limit (OnlineExtraTime::keptGoing() false) - null: no stop
        public null|int $timeUpStopMs = null,
        public bool $stoppedAtLimit = false,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'participantId' => $this->participantId,
            'entryId' => $this->entryId,
            'name' => $this->name,
            'country' => $this->country,
            'seen' => $this->seen,
            'readyAtMs' => $this->readyAtMs,
            'activeDeviceId' => $this->activeDeviceId,
            'readyClockRttMs' => $this->readyClockRttMs,
            'presence' => $this->presence,
            'otherDevice' => $this->otherDevice,
            'finish' => $this->finishMomentMs === null ? null : [
                'eventId' => $this->finishEventId,
                'momentMs' => $this->finishMomentMs,
                'receivedAtMs' => $this->finishReceivedAtMs,
            ],
            'candidate' => $this->candidateMomentMs === null ? null : [
                'eventId' => $this->candidateEventId,
                'momentMs' => $this->candidateMomentMs,
                'receivedAtMs' => $this->candidateReceivedAtMs,
                'count' => $this->candidates,
            ],
            'reported' => $this->reportedPieces === null ? null : [
                'measure' => $this->reportedMeasure,
                'pieces' => $this->reportedPieces,
            ],
            'review' => $this->review,
            'flags' => $this->flags,
            'photo' => $this->photoUrl === null ? null : [
                'mediaId' => $this->photoMediaId,
                'takenMs' => $this->photoTakenMs,
                'url' => $this->photoUrl,
            ],
            // Only then - every other row keeps its keys
            ...($this->waitsLateMs === null ? [] : ['waitsLateMs' => $this->waitsLateMs]),
            ...($this->waitsForPictures ? ['waitsForPictures' => true] : []),
            ...($this->resultRemoved ? ['resultRemoved' => true] : []),
            ...($this->waitsAfterRemoval ? ['waitsAfterRemoval' => true] : []),
            ...($this->ahead === null ? [] : ['ahead' => $this->ahead]),
            ...($this->staysOn === null ? [] : ['staysOn' => $this->staysOn]),
            ...($this->timeUpStopMs === null ? [] : ['timeUpStop' => ['momentMs' => $this->timeUpStopMs, 'atLimit' => $this->stoppedAtLimit]]),
        ];
    }
}
