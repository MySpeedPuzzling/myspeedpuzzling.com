<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Message\WithdrawOnlineMediaConsent;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class WithdrawOnlineMediaConsentHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     */
    public function __invoke(WithdrawOnlineMediaConsent $message): void
    {
        // Removed participants too: their photos are kept like anybody's
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);

        if ($participant->hasWithdrawnOnlineMediaConsent()) {
            return;
        }

        $participant->withdrawOnlineMediaConsent($this->clock->now());
        // Other puzzlers saw their table while they puzzled, if they had agreed to it (OnlineCallsAnswers): the pages drop it now
        $this->messageBus->dispatch(
            new SignalOnlineEventPeopleChanged($message->competitionId, camerasToo: false),
            [new DispatchAfterCurrentBusStamp()],
        );
    }
}
