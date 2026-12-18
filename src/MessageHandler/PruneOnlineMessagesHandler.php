<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PruneOnlineMessages;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The online rounds' messages - a puzzler's to the hosts and the hosts' to everybody (venue-parts.md §2, part F's
 * lounge chat later) - are kept as long as the venue's chat: `retentionDays` (30) after they arrived, then deleted in
 * one statement. Nothing references a message. Returns how many were deleted.
 */
#[AsMessageHandler]
readonly final class PruneOnlineMessagesHandler
{
    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PruneOnlineMessages $message): int
    {
        return $this->messageRepository->deleteReceivedBefore($this->clock->now()->modify("-{$message->retentionDays} days"));
    }
}
