<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PruneOnlineMessages;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\OnlineModerationActionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The online rounds' messages - a puzzler's to the hosts and the hosts' to everybody (venue-parts.md §2, part F's
 * lounge chat later) - are kept as long as the venue's chat: `retentionDays` (30) after they arrived, then deleted in
 * one statement (their reports go by the foreign key), and the lounge's moderation log. Returns how many messages were deleted.
 */
#[AsMessageHandler]
readonly final class PruneOnlineMessagesHandler
{
    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private OnlineModerationActionRepository $moderationActionRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PruneOnlineMessages $message): int
    {
        $before = $this->clock->now()->modify("-{$message->retentionDays} days");
        // The lounge's moderation log keeps the same 30 days (venue-parts.md §4 "What happened")
        $this->moderationActionRepository->deleteBefore($before);

        // Lounge messages go with the rest; their reports by the foreign key (ON DELETE CASCADE)
        return $this->messageRepository->deleteReceivedBefore($before);
    }
}
