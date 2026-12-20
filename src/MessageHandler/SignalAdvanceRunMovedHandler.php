<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetEventsOfAdvanceRun;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class SignalAdvanceRunMovedHandler
{
    public function __construct(
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private GetEventsOfAdvanceRun $getEventsOfAdvanceRun,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SignalAdvanceRunMoved $message): void
    {
        try {
            foreach ($this->getEventsOfAdvanceRun->withLoungeCamera($message->runId) as $competitionId => $cameraOn) {
                // The lounge names its generation too (LoungeVenue): nobody is given who was filming a moment ago
                $this->onlinePeopleDirectory->forget($competitionId);

                if ($cameraOn) {
                    $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competitionId));
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('The lounges were not told that somebody began or ended a recording', ['exception' => $e]);
        }
    }
}
