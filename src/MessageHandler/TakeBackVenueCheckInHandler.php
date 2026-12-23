<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamWriter;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantLinkAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host takes a wrong check-in back (docs/features/online-competitions/venue.md §3), under the event's participants
 * lock: the participant gets a new personal link (RegenerateOnlineToken's write - the old one stops at once, open pages
 * of it stop on their next state read), `checkedInAt` empties, and the check-ins that let somebody in are marked
 * `taken_back` - one is recorded when the participant was checked in another way - so the next check-in with their
 * name needs a host (GetVenueNameCandidates), and so does the next tap of a player linked to them (CheckInToVenueHandler).
 * An account link made with the check-in or after it goes (the host's yes made it, or whoever got in by the name signed
 * in on the competition page): the wrong account would keep the row, its result and the real person out. One the
 * participant had before the check-in stays - the participants sheet changes it - but no longer counts as confirmed, so the event page stops handing that
 * player the new link (the venue's next tap, a host's yes or opening the link signed in confirms it again).
 * The pairs and teams the check-in got into go with it while their round has not started (VenueTeamWriter::takeBack()).
 * Returns the token it replaced and those of the pairs/teams it changed: the caller forgets their cached heartbeat
 * lookups once committed.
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
        private RoundRegistrations $roundRegistrations,
        private VenueTeamWriter $teamWriter,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string>
     *
     * @throws CompetitionParticipantNotFound
     */
    public function __invoke(TakeBackVenueCheckIn $message): array
    {
        $now = $this->clock->now();
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $this->participantRepository->refresh($participant);
        $host = $this->playerRepository->get($message->actingPlayerId);

        $replaced = $participant->onlineToken;

        if ($replaced !== null) {
            $participant->assignOnlineToken(OnlineToken::generate(), $now);
        }

        $checkedInAt = $participant->checkedInAt;
        $participant->undoCheckIn();
        // The event page hands a linked player the link only while it is confirmed (GetEventAttendance)
        $participant->forgetOnlineLinkConfirmation();
        $records = $this->requestRepository->inOfParticipant($participant->id->toString());

        if (self::linkCameWithTheCheckIn($participant, $records, $checkedInAt)) {
            $this->roundRegistrations->releaseOwnChoicesOf([$participant]);
            $this->participantLinks->unlink($participant, ParticipantLinkAction::Unlinked, $host, $now);
            // The account's name goes with the link: the event's open online pages read who is who again (after the commit)
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($participant->competition->id->toString()), [new DispatchAfterCurrentBusStamp()]);
        }

        $changed = $this->teamWriter->takeBack($records, $participant, $now);
        $this->roundRegistrations->notLetInAfterAll($participant);

        foreach ($records as $record) {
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

        return $replaced !== null ? [$replaced, ...$changed] : $changed;
    }

    /**
     * The account was linked at the first check-in taken back, or later. Not a row the check-in itself made for a
     * signed-in player: that row is nobody else's, unlinked it would be a free name on the list.
     *
     * @param list<OnlineCheckInRequest> $records
     */
    private static function linkCameWithTheCheckIn(CompetitionParticipant $participant, array $records, null|DateTimeImmutable $checkedInAt): bool
    {
        if ($participant->player === null || $participant->connectedAt === null) {
            return false;
        }

        $since = $records === [] ? $checkedInAt : null;

        foreach ($records as $record) {
            if ($record->linkedAccount && $record->player !== null && $participant->isConnectedTo($record->player)) {
                return true;
            }

            if ($record->createdParticipant && $record->player !== null && $participant->isConnectedTo($record->player)) {
                return false;
            }

            if ($record->decidedAt !== null && ($since === null || $record->decidedAt < $since)) {
                $since = $record->decidedAt;
            }
        }

        return $since !== null && $participant->connectedAt >= $since;
    }
}
