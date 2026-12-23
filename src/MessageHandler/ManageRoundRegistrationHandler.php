<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Value\ParticipantSource;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundRegistration;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Services\CompetitionRegistrationMailer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\RegistrationEmail;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The organiser's side of a registration by rounds (docs/features/competitions-management/registration.md "Per round").
 * Giving a place is always their decision, above the round's or the event's limit too - as for the event's waitlist.
 * The same action again changes nothing and sends nothing; one action = at most one e-mail, whatever number of rounds.
 */
#[AsMessageHandler]
readonly final class ManageRoundRegistrationHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRoundRegistrationRepository $registrationRepository,
        private GetRoundRegistrations $getRoundRegistrations,
        private RoundRegistrations $roundRegistrations,
        private CompetitionRegistrationMailer $registrationMailer,
        private OnlinePersonalLinks $onlinePersonalLinks,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     * @throws RoundRegistrationRefused
     */
    public function __invoke(ManageRoundRegistration $message): void
    {
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);

        if ($participant->competition->takesRegistrationsByRound() === false) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::NotByRound);
        }

        $now = $this->clock->now();
        $current = $this->getRoundRegistrations->ofParticipant($message->competitionId, $participant->id->toString());

        if ($message->roundId !== null) {
            $roundId = strtolower($message->roundId);
            $current = isset($current[$roundId]) ? [$roundId => $current[$roundId]] : [];
        }

        if ($message->action === RoundRegistrationAction::UnmarkPaid && $message->roundId === null && $participant->registrationStatus === RegistrationStatus::Paid) {
            // Paid for the event and no round to pay for yet: the organiser takes that back
            $participant->unmarkPaid();

            if ($participant->source === ParticipantSource::SelfJoined && $current !== [] && array_all($current, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting())) {
                $participant->waitForAPlace($participant->registeredAt ?? $now);
            }

            return;
        }

        // Paid or checked in needs a place; giving one needs somebody who waits
        $theirs = array_filter(
            $current,
            static fn (RoundRegistrant $registrant): bool => $message->action->givesPlace() || $registrant->isWaiting() === false,
        );

        if ($theirs === []) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::NoPlace);
        }

        if ($message->action->givesPlace()) {
            $this->givePlaces($participant, $theirs, $message->action === RoundRegistrationAction::GivePlaceAndMarkPaid, $now);

            return;
        }

        $paid = [];

        foreach ($theirs as $roundId => $registrant) {
            $registration = $this->registrationRepository->getOrCreate($participant, $this->roundRegistrations->round($roundId));

            match ($message->action) {
                RoundRegistrationAction::MarkPaid => $registrant->isPaid() ? null : $paid[] = $this->markPaid($registration, $now),
                RoundRegistrationAction::UnmarkPaid => $registrant->isPaid() ? $registration->unmarkPaid() : null,
                RoundRegistrationAction::CheckIn => $registration->checkIn($now),
                RoundRegistrationAction::UndoCheckIn => $registration->undoCheckIn(),
                // Handled above (givePlaces())
                RoundRegistrationAction::GivePlace, RoundRegistrationAction::GivePlaceAndMarkPaid => null,
            };
        }

        if (
            $message->action === RoundRegistrationAction::UndoCheckIn
            && EventIsOnline::of($participant->competition) === false
            && array_all($this->registrationRepository->ofParticipant($participant), static fn (CompetitionRoundRegistration $registration): bool => $registration->checkedInAt === null)
        ) {
            // Checked in for the event before people chose their rounds: not here after all (an online event's is the venue's)
            $participant->undoCheckIn();
        }

        if ($paid !== []) {
            $this->registrationMailer->sendRoundsOf($participant, RegistrationEmail::Paid, $paid);
        }
    }

    private function markPaid(CompetitionRoundRegistration $registration, DateTimeImmutable $now): CompetitionRound
    {
        $registration->markPaid($now);

        return $registration->round;
    }

    /**
     * @param array<string, RoundRegistrant> $theirs
     */
    private function givePlaces(CompetitionParticipant $participant, array $theirs, bool $andMarkPaid, DateTimeImmutable $now): void
    {
        // Without the ones given already (a second click, another device)
        $given = array_map($this->roundRegistrations->round(...), array_keys(array_filter($theirs, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting())));

        if ($given === []) {
            return;
        }

        $isPaid = $this->roundRegistrations->givePlaces($participant, $given, $now);

        if ($andMarkPaid) {
            foreach ($given as $round) {
                $this->registrationRepository->getOrCreate($participant, $round)->markPaid($now);
            }
        }

        if ($participant->registrationStatus === RegistrationStatus::Waitlisted) {
            // Going with the first place - and the personal link of an online event comes with it
            // (PromoteParticipantFromWaitlistHandler; the query below reads the database, so the promotion is flushed first)
            $participant->promoteFromWaitlist();

            if ($this->onlinePersonalLinks->giveOwnLink($participant, $now) === false && $participant->onlineToken === null) {
                $this->entityManager->flush();
                $this->onlinePersonalLinks->giveMissingIfOnlineTimingIsUsed($participant->competition, $now);
            }
        }

        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($participant->competition->id->toString(), boardToo: true), [new DispatchAfterCurrentBusStamp()]);
        $this->registrationMailer->sendRoundsOf($participant, RegistrationEmail::Promoted, $given, paid: $andMarkPaid || $isPaid);
    }
}
