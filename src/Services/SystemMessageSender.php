<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\ChatMessage;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Message\ShowSystemMessagesLive;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Value\SystemMessageType;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

readonly final class SystemMessageSender
{
    public function __construct(
        private ConversationRepository $conversationRepository,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function sendToAllConversations(
        SellSwapListItem $sellSwapListItem,
        SystemMessageType $type,
        null|UuidInterface $targetPlayerId = null,
    ): void {
        $this->sendAboutListings([$sellSwapListItem], $type, $targetPlayerId);
    }

    /**
     * The same line in every conversation about any of the listings - written in one save. Open pages show it once
     * that is done (ShowSystemMessagesLive).
     *
     * @param array<SellSwapListItem> $sellSwapListItems
     */
    public function sendAboutListings(
        array $sellSwapListItems,
        SystemMessageType $type,
        null|UuidInterface $targetPlayerId = null,
    ): void {
        $conversations = $this->conversationRepository->findAllByListItems($sellSwapListItems);

        $now = $this->clock->now();
        $chatMessageIds = [];

        foreach ($conversations as $conversation) {
            $chatMessage = new ChatMessage(
                id: Uuid::uuid7(),
                conversation: $conversation,
                sender: null,
                content: '',
                sentAt: $now,
                systemMessageType: $type,
                systemMessageTargetPlayerId: $targetPlayerId,
            );

            $this->entityManager->persist($chatMessage);
            $conversation->updateLastMessageAt($now);
            $chatMessageIds[] = $chatMessage->id->toString();
        }

        $this->entityManager->flush();

        if ($chatMessageIds !== []) {
            $this->messageBus->dispatch(new ShowSystemMessagesLive($chatMessageIds), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
