<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\PlanOnlineTimelapseRender;
use SpeedPuzzling\Web\Message\PlanOnlineTimelapsesOfRound;
use SpeedPuzzling\Web\Query\GetOnlineTimelapseRun;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class PlanOnlineTimelapsesOfRoundHandler
{
    public function __construct(
        private OnlineTimelapseSettings $onlineTimelapseSettings,
        private GetOnlineTimelapseRun $getOnlineTimelapseRun,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(PlanOnlineTimelapsesOfRound $message): void
    {
        if ($this->onlineTimelapseSettings->isOn() === false) {
            return;
        }

        foreach ($this->getOnlineTimelapseRun->entriesWithoutVideo($message->roundId, $message->runStartedAtMs) as $onlineEntryId) {
            $this->messageBus->dispatch(new PlanOnlineTimelapseRender($onlineEntryId, $message->runStartedAtMs));
        }
    }
}
