<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PruneOnlineMessages;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Repository\OnlineModerationActionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The online rounds' messages - a puzzler's to the hosts, the hosts' to everybody or to one person (venue-parts.md §2)
 * and the lounge's chat (§4) - are kept `retentionDays` (30) after they arrived, then deleted in one statement; a
 * lounge line deleted by its writer or a host stays until then too (its text kept for the hosts' reports). The hosts'
 * reports of a line go with it (online_message_report, ON DELETE CASCADE); a report already handed to the admins keeps
 * its own copy in content_report, which this does not touch. The lounge's moderation log is kept the same 30 days, and so
 * are the lounge's camera rows (F2, OnlineLoungeCamera - a host's stop too) and its tables (F3, OnlineTable opened
 * before then, their seats by the foreign key).
 * Returns how many messages were deleted.
 */
#[AsMessageHandler]
readonly final class PruneOnlineMessagesHandler
{
    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private OnlineModerationActionRepository $moderationActionRepository,
        private OnlineLoungeCameraRepository $loungeCameraRepository,
        private OnlineTableRepository $onlineTableRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PruneOnlineMessages $message): int
    {
        $before = $this->clock->now()->modify("-{$message->retentionDays} days");
        // The lounge's moderation log keeps the same 30 days (venue-parts.md §4 "What happened")
        $this->moderationActionRepository->deleteBefore($before);
        $this->loungeCameraRepository->deleteShownBefore($before);
        $this->onlineTableRepository->deleteOpenedBefore($before);

        // Lounge lines (deleted ones too) go with the rest; their reports by the foreign key (ON DELETE CASCADE)
        return $this->messageRepository->deleteReceivedBefore($before);
    }
}
