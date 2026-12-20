<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\MarkOnlineMessageRead;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Use this time" (venue-parts.md §2): the message to the hosts is read - the first host counts. Nothing else is saved;
 * the review or the results desk then has the time filled in and the host saves there.
 */
#[AsMessageHandler]
readonly final class MarkOnlineMessageReadHandler
{
    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(MarkOnlineMessageRead $message): void
    {
        $this->messageRepository->getOfRound($message->roundId, $message->messageId)
            ->markRead($this->playerRepository->get($message->hostPlayerId), $this->clock->now());
    }
}
