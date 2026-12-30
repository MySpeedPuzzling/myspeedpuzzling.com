<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CompetitionRegistrationMailer;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\EventSpots;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantClaims;
use SpeedPuzzling\Web\Services\RegistrationOwnQuestions;
use SpeedPuzzling\Web\Value\ClaimOutcome;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * "I'm going" (docs/features/competitions-management/participants.md). On an event that manages registration
 * (registration.md) a new spot - joining yourself, or again after cancelling - is a registration: only while its window
 * is open, reserved under the capacity, waitlisted when full (first come, first served - JoinCompetition takes turns with
 * every other participant write of the event). Picking your name from the organiser's list is no new spot: it always
 * works and keeps the row's status - the organiser holds that spot; it is a claim (ParticipantClaims: linked at once,
 * or a request the organiser decides, participant-linking.md §5.1). Nothing at all on an event that is not publicly
 * visible - a draft, waiting for approval or rejected (docs/features/organizations/README.md, P17).
 */
#[AsMessageHandler]
readonly final class JoinCompetitionHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private ClockInterface $clock,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private EventSpots $eventSpots,
        private CompetitionRegistrationMailer $registrationMailer,
        private CompetitionSelfJoin $competitionSelfJoin,
        private ParticipantClaims $participantClaims,
        private MessageBusInterface $messageBus,
        private RegistrationOwnQuestions $ownQuestions,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws CompetitionParticipantNotFound
     * @throws RegistrationAnswersMissing
     * @throws RegistrationNotOpen
     * @throws RoundRegistrationRefused
     */
    public function __invoke(JoinCompetition $message): null|ClaimOutcome
    {
        // Only a publicly visible event can be joined (docs/features/organizations/README.md, P17): a draft, an event
        // waiting for approval or a rejected one has no public page - picking a name from its list included
        if ($this->isCompetitionPubliclyVisible->check($message->competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $player = $this->playerRepository->get($message->playerId);

        if ($message->participantId !== null) {
            // A claim from a name (participant-linking.md §5.1): linked at once, a request for the organiser, a dispute
            // or a neutral refusal - ParticipantClaims decides, everything checked before the first change.
            // Re-picking your own name keeps the link's moment (TimeProposalOwnership)
            return $this->participantClaims->claim(
                $this->competitionRepository->get($message->competitionId),
                $player,
                $this->participantRepository->get($message->participantId),
                $message->releasesOwnRegistration,
                $message->toldRoundIds,
            );
        }

        if ($this->getCompetitionParticipants->isPlayerSelfJoined($message->competitionId, $message->playerId)) {
            return null;
        }

        $competition = $this->competitionRepository->get($message->competitionId);

        if ($competition->takesRegistrationsByRound()) {
            // A registration there names its rounds (ChooseRegistrationRounds)
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::NoRound);
        }

        $asked = $competition->registrationManaged ? $this->ownQuestions->askedOf($competition) : [];
        $own = $this->ownQuestions->read($competition, $asked, $message->answers->ownAnswers, $message->playerId);

        if ($competition->registrationManaged) {
            RegistrationAnswersMissing::check($competition->registrationQuestions(), $message->answers, $own->refusals);
        }

        // A new spot of a managed event: decided before anything changes
        $spot = $competition->registrationManaged ? $this->eventSpots->forSomebodyNew($competition, $this->clock->now()) : null;

        $participant = $this->competitionSelfJoin->takeOwnRow($competition, $player);

        if ($spot !== null) {
            // A registration made again after cancelling starts fresh - at the end of the waitlist, not paid
            $participant->register($spot->status, $this->clock->now());
            $participant->answerRegistration($competition->registrationQuestions()->asked($message->answers), $this->clock->now());
            $this->ownQuestions->keep($participant, $asked, $own->answers, $this->clock->now());
            $this->registrationMailer->send($participant, $spot->email(), $spot->waitlistPosition);
        }

        $this->competitionSelfJoin->handOwnLink($participant);

        // Going again with the places they had: back in their rounds, one of which may run - the open online pages read it
        // again. A new row is in no round yet: nobody's page shows anything of it
        if ($this->competitionSelfJoin->isEntered($participant->id->toString())) {
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competition->id->toString(), boardToo: true), [new DispatchAfterCurrentBusStamp()]);
        }

        return null;
    }
}
