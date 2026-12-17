<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantLinkAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host takes a wrong check-in back (docs/features/online-competitions/venue.md §3), under the event's participants
 * lock: the participant gets a new personal link (RegenerateOnlineToken's write - the old one stops at once, open pages
 * of it stop on their next state read), `checkedInAt` empties, and the check-ins that let somebody in are marked
 * `taken_back` - one is recorded when the participant was checked in another way - so the next check-in with their
 * name needs a host (GetVenueNameCandidates), and so does the next tap of a player linked to them (CheckInToVenueHandler).
 * An account link the host's yes made is undone (`linkedAccount`, ParticipantLinks); one the participant had before
 * stays - the participants sheet changes it - but no longer counts as confirmed, so the event page stops handing that
 * player the new link (the venue's next tap, a host's yes or opening the link signed in confirms it again).
 * Returns the token it replaced: the caller forgets its cached heartbeat lookup once committed.
 */
#[AsMessageHandler]
readonly final class TakeBackVenueCheckInHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private OnlineCheckInRequestRepository $requestRepository,
        private OnlineVenueRepository $venueRepository,
        private PlayerRepository $playerRepository,
        private ParticipantLinks $participantLinks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     */
    public function __invoke(TakeBackVenueCheckIn $message): null|string
    {
        $now = $this->clock->now();
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $this->participantRepository->refresh($participant);
        $host = $this->playerRepository->get($message->actingPlayerId);

        $replaced = $participant->onlineToken;

        if ($replaced !== null) {
            $participant->assignOnlineToken(OnlineToken::generate(), $now);
        }

        $participant->undoCheckIn();
        // The event page hands a linked player the link only while it is confirmed (GetEventAttendance)
        $participant->forgetOnlineLinkConfirmation();
        $records = $this->requestRepository->inOfParticipant($participant->id->toString());

        foreach ($records as $record) {
            // The host's yes made the account link: the wrong person keeps no way back to the new link through it
            if ($record->linkedAccount && $record->player !== null && $participant->isConnectedTo($record->player)) {
                $this->participantLinks->unlink($participant, ParticipantLinkAction::Unlinked, $host, $now);
            }

            $record->takeBack($host, $now);
        }

        if ($records === []) {
            $competition = $participant->competition;
            $organization = $competition->organization ?? $competition->series?->organization;
            $venue = $organization !== null ? $this->venueRepository->findOfOrganization($organization->id->toString()) : null;

            if ($venue !== null) {
                $record = new OnlineCheckInRequest(
                    id: Uuid::uuid7(),
                    venue: $venue,
                    competition: $competition,
                    typedName: $participant->name,
                    player: $participant->player,
                    participant: $participant,
                    createdAt: $now,
                );
                $record->takeBack($host, $now);
                $this->requestRepository->save($record);
            }
        }

        return $replaced;
    }
}
