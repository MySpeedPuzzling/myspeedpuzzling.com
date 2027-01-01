<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\DeliverLiveCard;
use SpeedPuzzling\Web\Message\EndStoppedStopwatchCard;
use SpeedPuzzling\Web\Message\SendStopwatchCards;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Repository\LiveCardTokenRepository;
use SpeedPuzzling\Web\Repository\PushDeviceRepository;
use SpeedPuzzling\Web\Services\LiveCard\StopwatchCardComposer;
use SpeedPuzzling\Web\Value\LiveCardRevision;
use SpeedPuzzling\Web\Value\PushPlatform;
use SpeedPuzzling\Web\Value\StopwatchCardId;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Which phones hear of a changed stopwatch (docs/features/mobile-apps/push-notifications.md "Lock screen cards: which phones hear
 * of a change"): iPhones by the card's id, whoever's they are; Android phones, which have no card tokens, through the devices of
 * the stopwatch's player. Never the phone that made the change.
 */
#[AsMessageHandler]
readonly final class SendStopwatchCardsHandler
{
    public function __construct(
        private GetStopwatch $getStopwatch,
        private LiveCardTokenRepository $liveCardTokenRepository,
        private PushDeviceRepository $pushDeviceRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SendStopwatchCards $message): void
    {
        $now = $this->clock->now();

        try {
            $stopwatch = $this->getStopwatch->byId($message->stopwatchId);
            $revision = LiveCardRevision::ofStopwatch($stopwatch->lapCount, $stopwatch->status === StopwatchStatus::Running);
            $isOver = $stopwatch->status === StopwatchStatus::Finished;
        } catch (StopwatchNotFound) {
            // Deleted since: its own message has the revision
            if ($message->lastRevision === null) {
                return;
            }

            $stopwatch = null;
            $revision = $message->lastRevision;
            $isOver = true;
        }

        foreach ($this->liveCardTokenRepository->findAllOfCard(StopwatchCardId::of($message->stopwatchId)) as $token) {
            if ($token->installationId !== $message->exceptInstallationId) {
                $this->messageBus->dispatch(new DeliverLiveCard(PushPlatform::Ios, $token->id->toString(), $message->stopwatchId, $revision, $isOver, $now));
            } elseif ($isOver) {
                // Its page takes the card away
                $this->liveCardTokenRepository->delete($token);
            }
        }

        foreach ($this->pushDeviceRepository->findAllOfPlayer($message->playerId) as $device) {
            if ($device->platform === PushPlatform::Android && $device->drawsLiveCards() && $device->installationId !== $message->exceptInstallationId) {
                $this->messageBus->dispatch(new DeliverLiveCard(PushPlatform::Android, $device->id->toString(), $message->stopwatchId, $revision, $isOver, $now));
            }
        }

        if ($stopwatch !== null && $stopwatch->status === StopwatchStatus::Paused && $stopwatch->lastEnd !== null) {
            $goesInMs = (int) $stopwatch->lastEnd->format('Uv') + StopwatchCardComposer::STOPPED_SHOWN_MS - (int) $now->format('Uv');

            // The phone that stopped it too: an iPhone takes no card away by itself while the app is asleep. At once when the Stop
            // waited on a phone without a connection for longer than that
            $this->messageBus->dispatch(new EndStoppedStopwatchCard($message->stopwatchId, $revision), [new DelayStamp(max(0, $goesInMs))]);
        }
    }
}
