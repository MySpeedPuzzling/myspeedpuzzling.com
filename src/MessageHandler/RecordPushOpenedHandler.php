<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RecordPushOpened;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SentPushRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Only the push's own player opens it - a marker in a link somebody shared, an unknown or malformed id are ignored
 * without a word. The first open counts (SentPush::recordOpen()).
 */
#[AsMessageHandler]
readonly final class RecordPushOpenedHandler
{
    public function __construct(
        private SentPushRepository $sentPushRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordPushOpened $message): void
    {
        if (Uuid::isValid($message->sentPushId) === false) {
            return;
        }

        $push = $this->sentPushRepository->find($message->sentPushId);

        if ($push === null || $push->openedAt !== null) {
            return;
        }

        $player = $this->playerRepository->findByUserId($message->userId);

        if ($player === null || $player->id->equals($push->player->id) === false) {
            return;
        }

        $push->recordOpen($this->clock->now());
    }
}
