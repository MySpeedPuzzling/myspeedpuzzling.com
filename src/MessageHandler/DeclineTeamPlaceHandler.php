<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\DeclineTeamPlace;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\WholeTeamNotifications;
use SpeedPuzzling\Web\Services\WholeTeams;
use SpeedPuzzling\Web\Value\WholeTeamRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Whoever holds the link says it for the name on it - never for an account: that person leaves by themselves. Only the places
 * a captain wrote them down for go; rounds they have another way stay, with a new link the organisers can give them.
 */
#[AsMessageHandler]
readonly final class DeclineTeamPlaceHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private WholeTeams $wholeTeams,
        private RoundRegistrations $roundRegistrations,
        private WholeTeamNotifications $changes,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws WholeTeamRefused
     */
    public function __invoke(DeclineTeamPlace $message): void
    {
        try {
            $person = $this->participantRepository->getByClaimToken($message->token);
        } catch (CompetitionParticipantNotFound) {
            throw new WholeTeamRefused(WholeTeamRefusal::NotInTeam);
        }

        // As it is now, under the lock - not as an earlier read of this request left it
        $this->participantRepository->refresh($person);
        $competitionId = $person->competition->id->toString();

        if (
            $person->claimToken !== $message->token
            || $competitionId !== strtolower($message->competitionId)
            || $person->isDeleted()
            || $this->isCompetitionPubliclyVisible->check($competitionId) === false
        ) {
            throw new WholeTeamRefused(WholeTeamRefusal::NotInTeam);
        }

        if (WholeTeams::isOpen($person) === false) {
            throw new WholeTeamRefused(WholeTeamRefusal::Taken);
        }

        $entries = $this->wholeTeams->placesGivenTo($person);
        $this->changes->notPlaying($person, $entries);
        $this->roundRegistrations->giveTeamPlacesUp($person, $entries, $this->clock->now());
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }
}
