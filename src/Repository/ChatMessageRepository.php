<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\ChatMessage;
use SpeedPuzzling\Web\Exceptions\ChatMessageNotFound;

readonly final class ChatMessageRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws ChatMessageNotFound
     */
    public function get(string $chatMessageId): ChatMessage
    {
        if (!Uuid::isValid($chatMessageId)) {
            throw new ChatMessageNotFound();
        }

        $chatMessage = $this->entityManager->find(ChatMessage::class, $chatMessageId);

        if ($chatMessage === null) {
            throw new ChatMessageNotFound();
        }

        return $chatMessage;
    }

    public function save(ChatMessage $chatMessage): void
    {
        $this->entityManager->persist($chatMessage);
    }

    /**
     * With everything a line in an open chat shows - in one statement.
     *
     * @param list<string> $chatMessageIds
     * @return list<ChatMessage> in the order they were written
     */
    public function findWithConversation(array $chatMessageIds): array
    {
        /** @var list<ChatMessage> $chatMessages */
        $chatMessages = $this->entityManager->createQueryBuilder()
            ->select('message', 'conversation', 'initiator', 'recipient', 'puzzle', 'manufacturer', 'listing')
            ->from(ChatMessage::class, 'message')
            ->join('message.conversation', 'conversation')
            ->leftJoin('conversation.initiator', 'initiator')
            ->leftJoin('conversation.recipient', 'recipient')
            ->leftJoin('conversation.puzzle', 'puzzle')
            ->leftJoin('puzzle.manufacturer', 'manufacturer')
            ->leftJoin('conversation.sellSwapListItem', 'listing')
            ->where('AMONG_UUIDS(message.id, :ids) = true')
            ->setParameter('ids', AmongUuidsFunction::listOf($chatMessageIds))
            ->orderBy('message.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $chatMessages;
    }
}
