<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\LeaveWholeTeam;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\TeammateLeftNotifications;
use SpeedPuzzling\Web\Services\WholeTeamNotifications;
use SpeedPuzzling\Web\Services\WholeTeams;
use SpeedPuzzling\Web\Value\ParticipantSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The captain leaves it only to somebody who took their place. Whoever has nothing else at the event is not registered any more.
 */
#[AsMessageHandler]
readonly final class LeaveWholeTeamHandler
{
    public function __construct(
        private WholeTeams $wholeTeams,
        private RoundRegistrations $roundRegistrations,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private TeammateLeftNotifications $notifications,
        private WholeTeamNotifications $changes,
        private GetRoundRegistrations $getRoundRegistrations,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws WholeTeamRefused
     */
    public function __invoke(LeaveWholeTeam $message): void
    {
        $actor = $message->actor;
        [$registration, $entry] = $this->wholeTeams->placeOf($actor);
        $this->wholeTeams->mustBeAhead($entry);
        $person = $entry->participant;

        if ($registration->captain === $person) {
            $next = $this->wholeTeams->whoTookTheirPlace($registration, $message->nextCaptainId ?? '');
            $this->roundRegistrations->handTeamOver($registration, $next);
            $this->changes->handedOver($registration, $person, $next);
        } else {
            $this->notifications->leaves($person, [$entry]);
        }

        $this->roundRegistrations->giveTeamPlacesUp($person, [$entry], $this->clock->now());

        if ($person->source === ParticipantSource::SelfJoined && $this->hasNothingLeft($person)) {
            $this->messageBus->dispatch($actor->guestRegistrationId !== null
                ? new CancelGuestRegistration($actor->competitionId, $actor->guestRegistrationId)
                : new LeaveCompetition($actor->competitionId, $actor->playerId ?? ''));

            return;
        }

        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($actor->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }

    /** A payment of their own keeps them on the organisers' list: nobody asked them about it here */
    private function hasNothingLeft(CompetitionParticipant $person): bool
    {
        return $this->participantRoundRepository->ofParticipant($person->id->toString()) === []
            && $this->getRoundRegistrations->ofParticipant($person->competition->id->toString(), $person->id->toString())->rounds === []
            && $this->roundRegistrations->hasPayment($person) === false;
    }
}
