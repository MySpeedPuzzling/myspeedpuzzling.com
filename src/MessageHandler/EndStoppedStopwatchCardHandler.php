<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\DeliverLiveCard;
use SpeedPuzzling\Web\Message\EndStoppedStopwatchCard;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Repository\LiveCardTokenRepository;
use SpeedPuzzling\Web\Value\LiveCardRevision;
use SpeedPuzzling\Web\Value\PushPlatform;
use SpeedPuzzling\Web\Value\StopwatchCardId;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class EndStoppedStopwatchCardHandler
{
    public function __construct(
        private GetStopwatch $getStopwatch,
        private LiveCardTokenRepository $liveCardTokenRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(EndStoppedStopwatchCard $message): void
    {
        try {
            $stopwatch = $this->getStopwatch->byId($message->stopwatchId);
        } catch (StopwatchNotFound) {
            return;
        }

        if ($stopwatch->status !== StopwatchStatus::Paused || LiveCardRevision::ofStopwatch($stopwatch->lapCount, false) !== $message->revision) {
            return;
        }

        foreach ($this->liveCardTokenRepository->findAllOfCard(StopwatchCardId::of($message->stopwatchId)) as $token) {
            $this->messageBus->dispatch(new DeliverLiveCard(PushPlatform::Ios, $token->id->toString(), $message->stopwatchId, $message->revision, true, $this->clock->now()));
        }
    }
}
