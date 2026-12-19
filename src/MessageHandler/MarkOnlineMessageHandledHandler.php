<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\MarkOnlineMessageHandled;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Handled" on a message to the hosts in the control room (venue-parts.md §2) - the first host counts
 */
#[AsMessageHandler]
readonly final class MarkOnlineMessageHandledHandler
{
    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(MarkOnlineMessageHandled $message): void
    {
        $this->messageRepository->getOfRound($message->roundId, $message->messageId)
            ->markHandled($this->playerRepository->get($message->hostPlayerId), $this->clock->now());
    }
}
