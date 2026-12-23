<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineAdvancePermission;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRequest;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRequestNotFound;
use SpeedPuzzling\Web\Message\AnswerAdvanceRequest;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvancePermissionRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\OnlineAdvanceRequestStatus;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class AnswerAdvanceRequestHandler
{
    public function __construct(
        private OnlineAdvanceRequestRepository $requestRepository,
        private OnlineAdvancePermissionRepository $permissionRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionSelfJoin $competitionSelfJoin,
        private VenueNameMatcher $nameMatcher,
        private PlayerRepository $playerRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private AdvanceSolving $advanceSolving,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private RoundRegistrations $roundRegistrations,
    ) {
    }

    /**
     * @throws OnlineAdvanceRequestNotFound
     * @throws CompetitionParticipantNotFound
     * @throws OnlineAdvanceRefused
     */
    public function __invoke(AnswerAdvanceRequest $message): void
    {
        $request = $this->requestRepository->getOfRound($message->roundId, $message->requestId);

        if ($request->round->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new OnlineAdvanceRequestNotFound();
        }

        if ($request->status !== OnlineAdvanceRequestStatus::Pending) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::ANSWERED);
        }

        $now = $this->clock->now();

        if ($message->accept === false) {
            $request->decline($now);

            return;
        }

        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        // Recording was turned off after they asked: no permission, no new person on the list
        if ($onlineRound === null || $this->advanceSolving->isRecordingPossible($onlineRound) === false) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NO_RECORDING);
        }

        $host = $this->playerRepository->get($message->actingPlayerId);
        $participant = $message->participantId === null ? $this->newPerson($request) : $this->known($request, $message->participantId);

        if ($participant->onlineToken === null) {
            $participant->assignOnlineToken(OnlineToken::generate(), $now);
        }

        if ($this->permissionRepository->find($message->roundId, $participant->id->toString()) === null) {
            $this->permissionRepository->save(new OnlineAdvancePermission(Uuid::uuid7(), $request->round, $participant, $host, $now, throughLink: true));
        }

        $request->admit($participant, $now);
    }

    private function known(OnlineAdvanceRequest $request, string $participantId): CompetitionParticipant
    {
        $participant = $this->participantRepository->getActiveOfCompetition($request->round->competition->id->toString(), $participantId);

        // The yes hands out this person's personal link: never an account holder's to somebody who is not signed in as them
        if ($participant->player !== null && ($request->player === null || $participant->isConnectedTo($request->player) === false)) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::OTHER_ACCOUNT);
        }

        if ($this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $request->round->id->toString()) === null) {
            $this->enter($request, $participant);
        }

        return $participant;
    }

    private function newPerson(OnlineAdvanceRequest $request): CompetitionParticipant
    {
        $competition = $request->round->competition;

        if ($request->round->category !== RoundCategory::Solo) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_IN_ROUND);
        }

        if ($this->nameMatcher->match($competition->id->toString(), $request->typedName)->exact !== []) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NAME_TAKEN);
        }

        if ($request->player !== null) {
            $participant = $this->competitionSelfJoin->takeOwnRow($competition, $request->player, ParticipantLinkMethod::JoinLink);
        } else {
            $participant = new CompetitionParticipant(
                id: Uuid::uuid7(),
                name: $request->typedName,
                country: null,
                competition: $competition,
                source: ParticipantSource::Manual,
            );
            $this->participantRepository->save($participant);
        }

        if ($competition->registrationManaged && $participant->registrationStatus === null) {
            $participant->register(RegistrationStatus::Reserved, $this->clock->now());
        }

        if ($this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $request->round->id->toString()) === null) {
            $this->enter($request, $participant);
        } else {
            // Back with the place they had before
            $this->signal($request);
        }

        return $participant;
    }

    /**
     * Only into a solo round: a pair/team is put together on the participants sheet
     */
    private function enter(OnlineAdvanceRequest $request, CompetitionParticipant $participant): void
    {
        if ($request->round->category !== RoundCategory::Solo) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_IN_ROUND);
        }

        $entry = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $request->round);
        $this->participantRoundRepository->save($entry);
        $this->roundRegistrations->entriesMade($entry);
        $this->signal($request);
    }

    /**
     * Somebody new in the round: the open pages read again who is who (nothing about why)
     */
    private function signal(OnlineAdvanceRequest $request): void
    {
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($request->round->competition->id->toString(), boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }
}
