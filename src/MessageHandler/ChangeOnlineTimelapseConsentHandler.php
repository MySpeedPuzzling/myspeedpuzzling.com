<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\ChangeOnlineTimelapseConsent;
use SpeedPuzzling\Web\Message\DeleteOnlineMediaOfParticipant;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Answers whether time-lapse pictures may now be taken (CompetitionParticipant::wantsOnlineTimelapse()) - a withdrawn
 * media consent keeps it off whatever the switch says. Switched off after it was on: the time-lapse pictures taken so far
 * go too, after the commit (DeleteOnlineMediaOfParticipant, time-lapse only - the evidence stays).
 */
#[AsMessageHandler]
readonly final class ChangeOnlineTimelapseConsentHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     */
    public function __invoke(ChangeOnlineTimelapseConsent $message): bool
    {
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
        $wasOn = $participant->onlineTimelapseConsentAt !== null;
        $participant->changeOnlineTimelapseConsent($message->given, $this->clock->now());

        if ($wasOn && $message->given === false) {
            $this->messageBus->dispatch(
                new DeleteOnlineMediaOfParticipant($participant->id->toString(), timelapseOnly: true),
                [new DispatchAfterCurrentBusStamp()],
            );
        }

        return $participant->wantsOnlineTimelapse();
    }
}
