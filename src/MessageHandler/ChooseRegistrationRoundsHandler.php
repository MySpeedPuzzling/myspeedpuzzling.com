<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\RoundChoicePlacement;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Services\CompetitionRegistrationMailer;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A player's choice of rounds (docs/features/competitions-management/registration.md "Per round"): a first registration,
 * more rounds, rounds given back. Everything is decided before the first change; one e-mail for all the rounds added,
 * none for giving back. Giving back the last round of one's own registration cancels it (LeaveCompetition).
 */
#[AsMessageHandler]
readonly final class ChooseRegistrationRoundsHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionParticipantRepository $participantRepository,
        private PlayerRepository $playerRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private GetRoundRegistrations $getRoundRegistrations,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private RoundRegistrations $roundRegistrations,
        private CompetitionSelfJoin $competitionSelfJoin,
        private CompetitionRegistrationMailer $registrationMailer,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws RegistrationAnswersMissing
     * @throws RegistrationNotOpen
     * @throws RoundRegistrationRefused
     */
    public function __invoke(ChooseRegistrationRounds $message): RoundChoicePlan
    {
        if ($this->isCompetitionPubliclyVisible->check($message->competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $competition = $this->competitionRepository->get($message->competitionId);

        if ($competition->takesRegistrationsByRound() === false) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::NotByRound);
        }

        $now = $this->clock->now();
        $player = $this->playerRepository->get($message->playerId);
        $participant = $this->playersRow($message->competitionId, $message->playerId);

        $leaving = null;

        if ($message->notOnTheList && $participant?->source !== ParticipantSource::SelfJoined) {
            // The name they were connected to is not them: takeOwnRow() lets go of it. What they chose on it goes on with them
            // or is given back, the organiser's rounds of it stay
            $leaving = $participant;
            $participant = null;
        }

        $plan = $this->roundRegistrations->plan(
            $competition,
            $participant,
            $message->addRoundIds,
            $message->cancelRoundIds,
            $message->divisionId,
            $now,
            $message->releasedPayments,
            recordedRoundIds: $participant === null ? $this->competitionSelfJoin->roundsKeptByARecord($message->competitionId, $message->playerId) : [],
            leaving: $leaving,
        );

        if ($plan->leavesNothing() && $participant?->source === ParticipantSource::SelfJoined) {
            $this->messageBus->dispatch(new LeaveCompetition($message->competitionId, $message->playerId, releasedPayments: $message->releasedPayments));

            return $plan;
        }

        // Asked with the first choice only: whoever has rounds already answered then, or was there before the question
        $isFirstChoice = $participant === null || $this->getRoundRegistrations->ofParticipant($message->competitionId, $participant->id->toString())->rounds === [];

        if ($isFirstChoice) {
            RegistrationAnswersMissing::check($competition->registrationQuestions(), $message->answers);
        }

        // Everything is decided - from here on, the writes
        if ($leaving !== null) {
            $this->roundRegistrations->releaseOwnChoices($leaving, withPayments: true, exceptRoundIds: array_map(static fn (RoundChoicePlacement $placement): string => $placement->round->id, $plan->added));
        }

        if ($participant === null) {
            $participant = $this->competitionSelfJoin->takeOwnRow($competition, $player);
            $participant->register($plan->holdsAPlace ? RegistrationStatus::Reserved : RegistrationStatus::Waitlisted, $now);
            $this->competitionSelfJoin->handOwnLink($participant);
        }

        if ($isFirstChoice) {
            $participant->answerRegistration($competition->registrationQuestions()->asked($message->answers), $now);
        }

        $wasGoing = $participant->isGoing();
        $this->roundRegistrations->apply($participant, $plan, $now);

        if ($wasGoing === false && $participant->isGoing() && $participant->source === ParticipantSource::SelfJoined) {
            // Going only now: their personal link of an online event comes with the place
            $this->competitionSelfJoin->handOwnLink($participant);
        }

        if ($plan->added !== []) {
            $this->registrationMailer->sendRounds($participant, $plan, $this->roundRegistrations->owes($participant));
        }

        if ($plan->placed() !== [] || $plan->cancelledRoundIds !== []) {
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
        }

        return $plan;
    }

    /**
     * The player's live row at the event - one that is going first, when they somehow hold two
     */
    private function playersRow(string $competitionId, string $playerId): null|CompetitionParticipant
    {
        $rows = array_map(
            $this->participantRepository->get(...),
            $this->getCompetitionParticipants->getPlayerConnections($competitionId, $playerId),
        );

        return array_find($rows, static fn (CompetitionParticipant $row): bool => $row->isGoing()) ?? $rows[0] ?? null;
    }
}
