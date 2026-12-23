<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use SensitiveParameter;
use SpeedPuzzling\Web\Query\GetRefusedParticipantLinks;
use SpeedPuzzling\Web\Query\GetVenueReplacement;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\ParticipantLinkRequestRepository;
use SpeedPuzzling\Web\Results\VenueAccountOffer;

/**
 * "Is this you?" for a signed-in player linked to nobody of the event, at a door whose signed-in people pick or join
 * (VenueDoorSignedIn::PickOrJoin, docs/features/online-competitions/venue.md §3 "As built: signed-in people not on the
 * list"): the names of the event's list that match the player's own profile name closely enough for one tap
 * (VenueNameMatcher::isOneTapMatch() - the profile name is the player's own to change, so a loose match is a host's
 * decision) and are free (VenueNameCandidate::isFree(): no account, not used, not kept for an invited account, going) -
 * and that no other account asks the organiser for (a pending link request: the link would pass over it). At most
 * MOST_OFFERED; more = none, a host decides. Read by CheckInToVenueHandler, which decides under the event's lock, and by
 * the venue page to show the question. It shows free names of the list that match the viewer's own profile name, so a
 * name typed there can still learn that such a free place exists - the narrow rule and the limit keep that small. The
 * page names a place by an opaque token (keyed by the app's secret and the viewer), never by its id.
 */
readonly final class VenueAccountMatches
{
    public const int MOST_OFFERED = 3;

    public function __construct(
        private VenueNameMatcher $nameMatcher,
        private ParticipantLinkRequestRepository $linkRequestRepository,
        private OnlineCheckInRequestRepository $requestRepository,
        private GetVenueReplacement $getVenueReplacement,
        private GetRefusedParticipantLinks $getRefusedParticipantLinks,
        private GuestRegistrationRepository $guestRegistrationRepository,
        #[SensitiveParameter]
        private string $kernelSecret,
    ) {
    }

    public function of(string $competitionId, string $playerId, null|string $profileName): VenueAccountOffer
    {
        // The participant-linking rules hold here too (participant-linking.md D11): a pair the organiser declined or said
        // "Not this person" to, or the player said "Not me" to, is never offered; three refusals by the organiser end the
        // player's own way in at this event - a host decides
        $refused = $this->getRefusedParticipantLinks->ofPlayer($competitionId, $playerId);

        if ($refused['organiserRefusals'] >= GetRefusedParticipantLinks::REFUSALS_UNTIL_NO_MORE_CLAIMS) {
            return new VenueAccountOffer([], [], claimsEnded: true);
        }

        $name = trim($profileName ?? '');
        $matches = $name === '' ? null : $this->nameMatcher->match($competitionId, $name);

        if ($matches === null || $matches->isEmpty()) {
            return new VenueAccountOffer([], []);
        }

        $neverOffered = array_fill_keys($refused['participantIds'], true);

        foreach ($this->linkRequestRepository->pendingOfCompetition($competitionId) as $request) {
            if ($request->player->id->toString() !== strtolower($playerId)) {
                $neverOffered[$request->participant->id->toString()] = true;
            }
        }

        $offered = [];
        $tokens = [];
        $hostDecides = false;

        foreach ($matches->all() as $candidate) {
            $id = strtolower($candidate->participantId);
            $tokens[$id] = substr(hash_hmac('sha256', 'venue-match|' . strtolower($playerId) . '|' . $id, $this->kernelSecret), 0, 24);

            if (
                $candidate->isFree()
                && isset($neverOffered[$id]) === false
                && isset($offered[$id]) === false
                // A host took its check-in back, or another person plays instead of it: a host decides again
                && $this->requestRepository->wasLastTakenBack($id) === false
                && $this->getVenueReplacement->isReplaced($id) === false
            ) {
                // Only a name close enough is one tap away; a free place matched only loosely may be them - a host decides,
                // never "None of these, I'm new" past it. So is one registered without an account (registration.md): its own
                // e-mail holds the link that connects it, a name never does
                if (VenueNameMatcher::isOneTapMatch($name, $candidate->name) && $this->guestRegistrationRepository->findOfParticipant($id) === null) {
                    $offered[$id] = $candidate;
                } else {
                    $hostDecides = true;
                }
            }
        }

        // More places than one tap should choose among: none offered, a host decides
        if (count($offered) > self::MOST_OFFERED) {
            return new VenueAccountOffer([], $tokens, hostDecides: true);
        }

        return new VenueAccountOffer(array_values($offered), $tokens, hostDecides: $hostDecides);
    }
}
