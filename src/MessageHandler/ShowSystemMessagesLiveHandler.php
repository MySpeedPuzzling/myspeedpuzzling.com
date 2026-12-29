<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\ChatMessage;
use SpeedPuzzling\Web\Message\ShowSystemMessagesLive;
use SpeedPuzzling\Web\Query\GetConversations;
use SpeedPuzzling\Web\Repository\ChatMessageRepository;
use SpeedPuzzling\Web\Services\MercureNotifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every line on its own into its chat, then each reader's badge and list of chats once. A hub that does not answer ends it at
 * the first call: the lines are saved and stand in the chat at its next load. Nothing here may fail the request - what it
 * is about is done.
 */
#[AsMessageHandler]
readonly final class ShowSystemMessagesLiveHandler
{
    public function __construct(
        private ChatMessageRepository $chatMessageRepository,
        private MercureNotifier $mercureNotifier,
        private GetConversations $getConversations,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ShowSystemMessagesLive $message): void
    {
        try {
            // The notifier logs the one call that failed
            $this->show($this->chatMessageRepository->findWithConversation($message->chatMessageIds));
        } catch (\Throwable $e) {
            $this->logger->warning('Could not show system messages live', [
                'exception' => $e,
            ]);
        }
    }

    /**
     * @param list<ChatMessage> $chatMessages
     */
    private function show(array $chatMessages): void
    {
        $readerIds = [];

        foreach ($chatMessages as $chatMessage) {
            if ($this->mercureNotifier->notifySystemMessage($chatMessage) === false) {
                return;
            }

            foreach ([$chatMessage->conversation->initiator, $chatMessage->conversation->recipient] as $reader) {
                if ($reader !== null) {
                    $readerIds[$reader->id->toString()] = true;
                }
            }
        }

        foreach (array_keys($readerIds) as $readerId) {
            if (
                $this->mercureNotifier->notifyUnreadCountChanged($readerId, $this->getConversations->countUnreadForPlayer($readerId)) === false
                || $this->mercureNotifier->notifyConversationListChanged($readerId) === false
            ) {
                return;
            }
        }
    }
}
