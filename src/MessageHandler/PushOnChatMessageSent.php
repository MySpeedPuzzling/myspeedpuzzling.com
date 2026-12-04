<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\ChatMessageSent;
use SpeedPuzzling\Web\Exceptions\ChatMessageNotFound;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\ChatMessageRepository;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Value\ConversationStatus;
use SpeedPuzzling\Web\Value\PushCategory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A chat message's push to the other side of the conversation (docs/features/mobile-apps/push-notifications.md). Only
 * accepted conversations: a request is announced by its NewConversationRequest notification, an ignored one stays quiet.
 */
#[AsMessageHandler]
readonly final class PushOnChatMessageSent
{
    public function __construct(
        private ChatMessageRepository $chatMessageRepository,
        private GetPushTargets $getPushTargets,
        private GetUserBlocks $getUserBlocks,
        private PushComposer $pushComposer,
        private PushFanOut $pushFanOut,
    ) {
    }

    /**
     * @throws ChatMessageNotFound
     */
    public function __invoke(ChatMessageSent $event): void
    {
        $chatMessage = $this->chatMessageRepository->get($event->chatMessageId->toString());
        $conversation = $chatMessage->conversation;

        if ($chatMessage->isSystemMessage() || $conversation->status !== ConversationStatus::Accepted) {
            return;
        }

        $recipient = $conversation->initiator?->id->toString() === $event->senderId ? $conversation->recipient : $conversation->initiator;

        if ($recipient === null || $chatMessage->readAt !== null) {
            return;
        }

        $recipientId = $recipient->id->toString();
        $deviceIds = $this->getPushTargets->devicesFor($recipientId, PushCategory::Messages);

        if ($deviceIds === [] || $this->getUserBlocks->blockedEitherWay($recipientId, [$event->senderId]) !== []) {
            return;
        }

        $this->pushFanOut->send($recipientId, $deviceIds, $this->pushComposer->forChatMessage(
            $conversation->id->toString(),
            // Named like the conversation page names them - the chat never masks a private player; without a name by
            // their code. A sender whose account was deleted meanwhile keeps only the stored name
            $chatMessage->sender->name ?? $chatMessage->senderName,
            $chatMessage->sender?->code,
            $chatMessage->content,
            $recipient->locale,
        ));
    }
}
