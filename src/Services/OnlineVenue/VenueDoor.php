<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetVenueEvents;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Results\VenueDoorAssessment;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;
use SpeedPuzzling\Web\Value\VenueDoorCredentials;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorProof;

/**
 * The online venue's door (docs/features/online-competitions/venue.md §3 "As built: the door") - the one rule of who is
 * recognised and who types the passcode, asked by the page (what it shows), by OnlineVenueAttempts' caller (what counts
 * as a wrong attempt) and, under the event's lock, by CheckInToVenueHandler, which decides. Recognised, strongest first
 * (VenueDoorProof):
 * 1. a host of the event (the caller says so);
 * 2. a signed-in player linked to a going place of this event whose link is proven
 *    (CompetitionParticipant::isProvenToBeThePlayers()) and whose last check-in no host took back - a "This is me" claim
 *    alone is nobody's proof;
 * 3. while the door remembers ($rememberDays): a guest's device whose signed cookie names a check-in at this venue that
 *    let a guest in - still admitted or accepted (a take-back ends it), its row still nobody's account, issued within the
 *    days and after "Forget all devices"; for a signed-in player their own latest check-in here, by the same rules;
 * 4. while the QR code stands for the passcode (VenueDoorPolicy::qrCounts()): the venue's current door key (VenueDoorKeys).
 * Being recognised replaces the passcode only. A closed venue opens for nobody.
 */
final readonly class VenueDoor
{
    public function __construct(
        private VenueDoorKeys $keys,
        private OnlineCheckInRequestRepository $requestRepository,
        private CompetitionParticipantRepository $participantRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private GetVenueEvents $getVenueEvents,
        private CompetitionRepository $competitionRepository,
    ) {
    }

    /**
     * Whether the venue's QR code with the door key stands for the passcode at any door in use - the venue's own, or the
     * own door of an event open now or coming next (an event may differ from its venue, ChangeEventVenueDoor). The key is
     * the venue's, one for all its events, so the team gets the code wherever one of these doors takes it.
     */
    public function qrCountsSomewhere(OnlineVenue $venue, DateTimeImmutable $now): bool
    {
        if ($venue->door()->qrCounts()) {
            return true;
        }

        $events = $this->getVenueEvents->ofOrganization($venue->organization->id->toString(), $now);

        foreach ([...$events['open'], ...($events['next'] !== null ? [$events['next']] : [])] as $event) {
            if ($venue->doorOf($this->competitionRepository->get($event->competitionId))->qrCounts()) {
                return true;
            }
        }

        return false;
    }

    public function assess(OnlineVenue $venue, VenueDoorPolicy $policy, string $competitionId, VenueDoorCredentials $credentials, DateTimeImmutable $now): VenueDoorAssessment
    {
        $remembered = $policy->remembers() ? $this->remembered($venue, $policy, $credentials, $now) : null;

        $proof = match (true) {
            $credentials->host => VenueDoorProof::Host,
            $credentials->playerId !== null && $this->hasProvenPlace($competitionId, $credentials->playerId) => VenueDoorProof::Account,
            $remembered !== null => VenueDoorProof::RememberedDevice,
            $policy->qrCounts() && $this->keys->matches($venue, $credentials->doorKey) => VenueDoorProof::VenueQr,
            default => VenueDoorProof::None,
        };

        return new VenueDoorAssessment($proof, $policy->asksPasscodeOf($proof), $remembered);
    }

    /**
     * Whether the door opens: the venue is open, and the passcode is right wherever it is asked
     */
    public function opens(OnlineVenue $venue, VenueDoorAssessment $assessment, VenueDoorCredentials $credentials): bool
    {
        return $venue->isOpen && ($assessment->asksPasscode === false || $venue->passcodeMatches($credentials->passcode));
    }

    private function hasProvenPlace(string $competitionId, string $playerId): bool
    {
        foreach ($this->getCompetitionParticipants->getPlayerConnections($competitionId, $playerId) as $participantId) {
            $participant = $this->participantRepository->get($participantId);

            if ($participant->isGoing() && $participant->isProvenToBeThePlayers() && $this->requestRepository->wasLastTakenBack($participantId) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * The place of the remembered check-in - null when the device or account is not remembered (any more)
     */
    private function remembered(OnlineVenue $venue, VenueDoorPolicy $policy, VenueDoorCredentials $credentials, DateTimeImmutable $now): null|CompetitionParticipant
    {
        if ($credentials->playerId !== null) {
            $checkIn = $this->requestRepository->latestInOfPlayerAtVenue($venue->id->toString(), $credentials->playerId);
            $since = $checkIn?->decidedAt;

            if ($checkIn === null || $since === null || self::isStillRemembered($venue, $policy, $since->getTimestamp(), $now) === false) {
                return null;
            }

            $participant = $checkIn->participant;

            return $participant !== null && $participant->isDeleted() === false && $checkIn->player !== null && $participant->isConnectedTo($checkIn->player) ? $participant : null;
        }

        if ($credentials->rememberedCheckInId === null || $credentials->rememberedSince === null) {
            return null;
        }

        if (self::isStillRemembered($venue, $policy, $credentials->rememberedSince, $now) === false) {
            return null;
        }

        $checkIn = $this->requestRepository->find($credentials->rememberedCheckInId);

        return $checkIn !== null && self::letAGuestIn($checkIn, $venue) ? $checkIn->participant : null;
    }

    private static function isStillRemembered(OnlineVenue $venue, VenueDoorPolicy $policy, int $since, DateTimeImmutable $now): bool
    {
        if ($since > $now->getTimestamp() || $since < $now->getTimestamp() - $policy->rememberDays * 86400) {
            return false;
        }

        return $venue->devicesForgottenAt === null || $since >= $venue->devicesForgottenAt->getTimestamp();
    }

    private static function letAGuestIn(OnlineCheckInRequest $checkIn, OnlineVenue $venue): bool
    {
        $participant = $checkIn->participant;

        return $checkIn->venue->id->equals($venue->id)
            && in_array($checkIn->status, [VenueCheckInStatus::Admitted, VenueCheckInStatus::Accepted], true)
            && $checkIn->player === null
            && $participant !== null
            && $participant->player === null
            && $participant->isDeleted() === false;
    }
}
