<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\ConfirmGuestRegistration;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Services\CompetitionRegistrationMailer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\EventSpots;
use SpeedPuzzling\Web\Services\RegistrationOwnQuestions;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\WholeTeams;
use SpeedPuzzling\Web\Value\GuestRegistrationRefusal;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Results\RoundChoicePlacement;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Makes the participant of a confirmed registration - self-joined, without a player (docs/features/competitions-management/
 * registration.md "Without an account"). First come, first served by the moment of the confirmation.
 */
#[AsMessageHandler]
readonly final class ConfirmGuestRegistrationHandler
{
    public function __construct(
        private GuestRegistrationRepository $guestRegistrationRepository,
        private CompetitionParticipantRepository $participantRepository,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private GetRegistrationRounds $getRegistrationRounds,
        private RoundRegistrations $roundRegistrations,
        private EventSpots $eventSpots,
        private OnlinePersonalLinks $onlinePersonalLinks,
        private CompetitionRegistrationMailer $registrationMailer,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private RegistrationOwnQuestions $ownQuestions,
        private WholeTeams $wholeTeams,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws GuestRegistrationNotFound
     * @throws GuestRegistrationRefused
     * @throws RegistrationNotOpen
     * @throws RoundRegistrationRefused
     */
    public function __invoke(ConfirmGuestRegistration $message): void
    {
        if ($this->isCompetitionPubliclyVisible->check($message->competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $registration = $this->guestRegistrationRepository->get($message->registrationId);
        $competition = $registration->competition;
        $now = $this->clock->now();

        if ($competition->id->toString() !== strtolower($message->competitionId)) {
            throw new GuestRegistrationNotFound();
        }

        if ($registration->isConfirmed()) {
            return;
        }

        if ($registration->isExpired($now)) {
            throw new GuestRegistrationRefused(GuestRegistrationRefusal::Expired);
        }

        if ($competition->takesGuestRegistrations() === false) {
            throw new GuestRegistrationRefused(GuestRegistrationRefusal::NotOffered);
        }

        $plan = $competition->takesRegistrationsByRound() ? $this->plan($registration, $now) : null;
        $spot = $plan === null ? $this->eventSpots->forSomebodyNew($competition, $now) : null;

        // Everything is decided - from here on, the writes
        $participant = new CompetitionParticipant(
            id: Uuid::uuid7(),
            name: $registration->name,
            country: $registration->country,
            competition: $competition,
            source: ParticipantSource::SelfJoined,
        );
        $participant->updateEmail($registration->email);
        $participant->assignClaimToken(OnlineToken::generate());
        $participant->register($spot->status ?? ($plan?->holdsAPlace === true ? RegistrationStatus::Reserved : RegistrationStatus::Waitlisted), $now);
        // Asked by the form only: a question the organiser added since then stops nobody here
        $participant->answerRegistration($registration->answers(), $registration->privacyTickedAt ?? $now);
        $this->ownQuestions->keepConfirmed(
            $participant,
            $registration->answers()->ownAnswers,
            array_map(static fn (RoundChoicePlacement $placement): string => $placement->round->id, $plan->added ?? []),
            $now,
        );
        $this->participantRepository->save($participant);
        $registration->confirm($participant, $now);

        if ($plan !== null) {
            $this->roundRegistrations->apply($participant, $plan, $now);
            $this->registrationMailer->sendRounds($participant, $plan, $this->roundRegistrations->owes($participant), $registration);
        } elseif ($spot !== null) {
            $this->registrationMailer->send($participant, $spot->email(), $spot->waitlistPosition, $registration);
        }

        $this->onlinePersonalLinks->giveGuestLink($participant, $now);

        if ($plan !== null && $plan->placed() !== []) {
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
        }
    }

    /**
     * The rounds asked for that are still offered - one that started or was left out meanwhile is no reason to lose the rest
     *
     * @throws RegistrationNotOpen
     * @throws RoundRegistrationRefused
     */
    private function plan(GuestRegistration $registration, \DateTimeImmutable $now): RoundChoicePlan
    {
        $rounds = $this->getRegistrationRounds->ofCompetition($registration->competition->id->toString());
        $offered = array_values(array_filter($registration->roundIds, static fn (string $id): bool => ($rounds[$id] ?? null)?->isOffered() === true));

        if ($offered === []) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::RoundNotOffered);
        }

        // More names than places since then, or a setting that has changed: they get their places all the same, the names are theirs to write again
        $teams = $this->wholeTeams->readAll($registration->competition, $offered, $registration->answers()->teams, null)->teams;

        return $this->roundRegistrations->plan($registration->competition, null, $offered, [], $registration->divisionId?->toString(), $now, teams: $teams);
    }
}
