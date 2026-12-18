<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;
use SpeedPuzzling\Web\Message\DeleteOnlineMessage;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A lounge message taken back (venue-parts.md §4): the writer their own only (`taken` otherwise), a host any of the
 * event (logged). The row stays deleted (`deleted_at`) until the 30-day prune, so a page that has it drops it; its text
 * is kept for the reports of it. Deleted already = nothing changes.
 */
#[AsMessageHandler]
readonly final class DeleteOnlineMessageHandler
{
    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private PlayerRepository $playerRepository,
        private LoungeLog $loungeLog,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineMessageNotFound
     * @throws LoungeRefused
     */
    public function __invoke(DeleteOnlineMessage $message): void
    {
        $onlineMessage = $this->messageRepository->getLoungeMessage($message->competitionId, $message->messageId);

        if ($message->hostPlayerId === null && $onlineMessage->participant?->id->toString() !== strtolower((string) $message->participantId)) {
            throw new LoungeRefused('taken');
        }

        if ($onlineMessage->deletedAt !== null) {
            return;
        }

        $host = $message->hostPlayerId === null ? null : $this->playerRepository->get($message->hostPlayerId);
        $onlineMessage->delete($host, $this->clock->now());

        if ($message->hostPlayerId !== null) {
            $this->loungeLog->record($onlineMessage->competition, (string) $onlineMessage->scope, OnlineModerationActionType::DeleteMessage, $message->hostPlayerId, $onlineMessage->participant);
        }
    }
}
