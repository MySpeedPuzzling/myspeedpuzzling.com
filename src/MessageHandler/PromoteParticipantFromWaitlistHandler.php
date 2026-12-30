<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RegistrationNotManaged;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\PromoteParticipantFromWaitlist;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Services\CompetitionRegistrationMailer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\SpotGivenNotifications;
use SpeedPuzzling\Web\Value\RegistrationEmail;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The organiser decides who gets a free spot (the management page suggests the first in line) - promotion is never
 * automatic. Promoting above the capacity is the organiser's call too, like adding a participant by hand.
 */
#[AsMessageHandler]
readonly final class PromoteParticipantFromWaitlistHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRegistrationMailer $registrationMailer,
        private SpotGivenNotifications $spotGiven,
        private OnlinePersonalLinks $onlinePersonalLinks,
        private ClockInterface $clock,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     * @throws RegistrationNotManaged
     * @throws RoundRegistrationRefused
     */
    public function __invoke(PromoteParticipantFromWaitlist $message): void
    {
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);

        if ($participant->competition->registrationManaged === false) {
            throw new RegistrationNotManaged();
        }

        if ($participant->competition->registrationByRound) {
            // Places, payments and check-ins are per round there (ManageRoundRegistration)
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::ByRound);
        }

        if ($participant->effectiveRegistrationStatus() !== RegistrationStatus::Waitlisted) {
            // Promoted already (a second click, another device) - no change, no second e-mail
            return;
        }

        $participant->promoteFromWaitlist();
        // Entered in a round already, going only now (CompetitionParticipantGoing): the open online pages read it again
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);

        // A player who joined by themselves gets their personal link with the spot - on the event page
        // (docs/features/online-competitions/README.md §5.4); anybody else going without one gets it now too, never
        // later as a side effect of a page view (the partners of a join-link pair/team excepted - OnlineJoinLinkPartner).
        // The query reads the database: the promotion is flushed first (inside the middleware's transaction, under the
        // event's lock)
        if ($this->onlinePersonalLinks->giveOwnLink($participant, $this->clock->now()) === false && $participant->onlineToken === null) {
            $this->entityManager->flush();
            $this->onlinePersonalLinks->giveMissingIfOnlineTimingIsUsed($participant->competition, $this->clock->now());
        }

        $this->registrationMailer->send($participant, RegistrationEmail::Promoted);
        $this->spotGiven->tell($participant);
    }
}
