<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Push;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\SentPush;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SentPushRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * One DeliverPush per device of the player - unless the player's burst limit is used up (push_per_player: a busy
 * evening must not buzz the phone fifty times; the bell keeps everything).
 *
 * A push that goes out is written down first (`sent_push`, one row per push - persisted in the calling handler's
 * transaction) and its id rides in the push's path, so the tap's page request can record the open
 * (docs/features/mobile-apps/push-notifications.md "Opens").
 */
final readonly class PushFanOut
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private RateLimiterFactoryInterface $pushPerPlayerLimiter,
        private SentPushRepository $sentPushRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $deviceIds
     * @param null|NotificationType $notificationType null = a chat message
     * @param null|string $notificationId the bell row behind it, when the caller knows it
     *
     * @return bool false = the burst limit is used up, it was dropped
     *
     * @throws PlayerNotFound
     */
    public function send(
        string $playerId,
        array $deviceIds,
        PushMessage $message,
        null|NotificationType $notificationType = null,
        null|string $notificationId = null,
    ): bool {
        if ($deviceIds === []) {
            return true;
        }

        if ($this->pushPerPlayerLimiter->create($playerId)->consume()->isAccepted() === false) {
            $this->logger->info('Push dropped: the player\'s burst limit is used up', [
                'player' => $playerId,
                'category' => $message->category->value,
            ]);

            return false;
        }

        $now = $this->clock->now();

        $sentPush = new SentPush(
            id: Uuid::uuid7(),
            player: $this->playerRepository->get($playerId),
            category: $message->category,
            notificationType: $notificationType,
            notificationId: $notificationId !== null ? Uuid::fromString($notificationId) : null,
            devices: min(count($deviceIds), 32767),
            sentAt: $now,
        );
        $this->sentPushRepository->save($sentPush);

        $message = $message->withOpenMarker($sentPush->id->toString());

        foreach ($deviceIds as $deviceId) {
            $this->messageBus->dispatch(new DeliverPush($deviceId, $message, $now));
        }

        return true;
    }
}
