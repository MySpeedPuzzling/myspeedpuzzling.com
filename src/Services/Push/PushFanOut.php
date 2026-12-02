<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Push;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Value\PushMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * One DeliverPush per device of the player - unless the player's burst limit is used up (push_per_player: a busy
 * evening must not buzz the phone fifty times; the bell keeps everything).
 */
final readonly class PushFanOut
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private RateLimiterFactoryInterface $pushPerPlayerLimiter,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $deviceIds
     */
    public function send(string $playerId, array $deviceIds, PushMessage $message): void
    {
        if ($deviceIds === []) {
            return;
        }

        if ($this->pushPerPlayerLimiter->create($playerId)->consume()->isAccepted() === false) {
            $this->logger->info('Push dropped: the player\'s burst limit is used up', [
                'player' => $playerId,
                'category' => $message->category->value,
            ]);

            return;
        }

        $now = $this->clock->now();

        foreach ($deviceIds as $deviceId) {
            $this->messageBus->dispatch(new DeliverPush($deviceId, $message, $now));
        }
    }
}
