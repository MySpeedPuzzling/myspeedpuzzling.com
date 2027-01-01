<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Query\EventIsOnline;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Services\CompetitionRegistrationMailer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\SpotGivenNotifications;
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
        private GetRoundRegistrations $getRoundRegistrations,
        private RoundRegistrations $roundRegistrations,
        private CompetitionRegistrationMailer $registrationMailer,
        private SpotGivenNotifications $spotGiven,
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
        $theirs = $this->getRoundRegistrations->ofParticipant($message->competitionId, $participant->id->toString());

        if ($message->action === RoundRegistrationAction::UnmarkPaid) {
            $this->takePaymentsBack($participant, $theirs, $message, $now);

            return;
        }

        $here = $message->roundId === null ? $theirs->rounds : array_intersect_key($theirs->rounds, [strtolower($message->roundId) => true]);

        if ($message->action->givesPlace()) {
            if ($here === []) {
                throw new RoundRegistrationRefused(RoundRegistrationRefusal::NoPlace);
            }

            $this->givePlaces($participant, $here, $message->action === RoundRegistrationAction::GivePlaceAndMarkPaid, $now);

            return;
        }

        // Paid or checked in needs a place
        $places = array_filter($here, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false);

        if ($places === []) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::NoPlace);
        }

        match ($message->action) {
            RoundRegistrationAction::MarkPaid => $this->markPaid($participant, $places, $now),
            RoundRegistrationAction::CheckIn => $this->roundRegistrations->checkIn($participant, $this->roundsOf($places), $now),
            default => $this->undoCheckIn($participant, array_keys($places)),
        };
    }

    /**
     * What pays for the place in the round - or, of all rounds at once, everything they paid
     *
     * @throws RoundRegistrationRefused
     */
    private function takePaymentsBack(CompetitionParticipant $participant, PersonsRounds $theirs, ManageRoundRegistration $message, DateTimeImmutable $now): void
    {
        $here = $message->roundId !== null ? $theirs->places()[strtolower($message->roundId)] ?? null : null;

        if ($message->roundId !== null && $here === null) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::NoPlace);
        }

        $payments = match (true) {
            $here !== null => $here->payment !== null ? [$here->payment] : [],
            $message->onlyPaidAhead => $theirs->paidAhead,
            default => $theirs->payments(),
        };

        // Of a pair or team registered as a whole: everything that pays for it, or it would still be paid
        $ofTeams = array_merge(...array_map(
            static fn (RoundRegistrant $registrant): array => $registrant->team->payments ?? [],
            $here !== null ? [$here] : ($message->onlyPaidAhead ? [] : array_values($theirs->places())),
        ));

        if ($payments !== [] || $ofTeams !== []) {
            $this->roundRegistrations->takePaymentsBack($participant, $theirs, $payments, $now, $ofTeams);
        }
    }

    /**
     * @param array<string, RoundRegistrant> $places
     */
    private function markPaid(CompetitionParticipant $participant, array $places, DateTimeImmutable $now): void
    {
        $rounds = $this->roundsOf(array_filter($places, static fn (RoundRegistrant $registrant): bool => $registrant->isPaid() === false));

        if ($rounds !== []) {
            $this->roundRegistrations->markPaid($participant, $rounds, $now);
            $this->tellWhoPaid($participant, $places, $rounds);
        }
    }

    /**
     * A pair or team registered as a whole is paid by its captain, whoever of it the organiser had in front of them. One the
     * organisers look after has nobody who would want to read it
     *
     * @param array<string, RoundRegistrant> $places
     * @param non-empty-list<CompetitionRound> $rounds
     */
    private function tellWhoPaid(CompetitionParticipant $participant, array $places, array $rounds): void
    {
        $paidBy = [];

        foreach ($rounds as $round) {
            $team = $places[$round->id->toString()]->team;
            $payer = $team !== null ? $team->captainParticipantId : $participant->id->toString();

            if ($payer !== null) {
                $paidBy[$payer][] = $round;
            }
        }

        foreach ($paidBy as $participantId => $theirs) {
            $this->registrationMailer->sendRoundsOf($this->participantRepository->get((string) $participantId), RegistrationEmail::Paid, $theirs);
        }
    }

    /**
     * @param list<string> $roundIds
     */
    private function undoCheckIn(CompetitionParticipant $participant, array $roundIds): void
    {
        if ($this->roundRegistrations->undoCheckIn($participant, $roundIds) && EventIsOnline::of($participant->competition) === false) {
            // Checked in for the event before people chose their rounds: not here after all (an online event's is the venue's)
            $participant->undoCheckIn();
        }
    }

    /**
     * @param array<string, RoundRegistrant> $registrants
     *
     * @return list<CompetitionRound>
     */
    private function roundsOf(array $registrants): array
    {
        return array_map($this->roundRegistrations->round(...), array_keys($registrants));
    }

    /**
     * @param array<string, RoundRegistrant> $here
     */
    private function givePlaces(CompetitionParticipant $participant, array $here, bool $andMarkPaid, DateTimeImmutable $now): void
    {
        // Without the ones given already (a second click, another device)
        $given = $this->roundsOf(array_filter($here, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting()));

        if ($given === []) {
            return;
        }

        $this->roundRegistrations->givePlaces($participant, $given);

        if ($participant->registrationStatus === RegistrationStatus::Waitlisted) {
            // Going with the first place - and the personal link of an online event comes with it
            // (PromoteParticipantFromWaitlistHandler; the query below reads the database, so the promotion is flushed first)
            $participant->promoteFromWaitlist();

            if ($this->onlinePersonalLinks->giveOwnLink($participant, $now) === false && $participant->onlineToken === null) {
                $this->entityManager->flush();
                $this->onlinePersonalLinks->giveMissingIfOnlineTimingIsUsed($participant->competition, $now);
            }
        }

        $owes = $this->roundRegistrations->owes($participant);

        if ($andMarkPaid && $owes) {
            // Only the places given now, and of these the ones a payment of theirs does not pay for already
            $places = $this->getRoundRegistrations->ofParticipant($participant->competition->id->toString(), $participant->id->toString())->places();
            $this->roundRegistrations->markPaid($participant, array_values(array_filter(
                $given,
                static fn (CompetitionRound $round): bool => ($places[$round->id->toString()] ?? null)?->isPaid() === false,
            )), $now);
            $owes = false;
        }

        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($participant->competition->id->toString(), boardToo: true), [new DispatchAfterCurrentBusStamp()]);
        $this->registrationMailer->sendRoundsOf($participant, RegistrationEmail::Promoted, $given, $owes);
        $this->spotGiven->tell($participant, $given);
    }
}
