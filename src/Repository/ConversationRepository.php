<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Exceptions\ConversationNotFound;
use SpeedPuzzling\Web\Value\ConversationStatus;

readonly final class ConversationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws ConversationNotFound
     */
    public function get(string $conversationId): Conversation
    {
        if (!Uuid::isValid($conversationId)) {
            throw new ConversationNotFound();
        }

        $conversation = $this->entityManager->find(Conversation::class, $conversationId);

        if ($conversation === null) {
            throw new ConversationNotFound();
        }

        return $conversation;
    }

    public function save(Conversation $conversation): void
    {
        $this->entityManager->persist($conversation);
    }

    public function findPendingBetween(Player $initiator, Player $recipient): null|Conversation
    {
        return $this->entityManager->getRepository(Conversation::class)
            ->findOneBy([
                'initiator' => $initiator,
                'recipient' => $recipient,
                'status' => ConversationStatus::Pending,
            ]);
    }

    /**
     * The newest request the initiator has no answer to. An ignored one is among them, and nothing says which it is: to
     * whoever sent it both are "waiting" (docs/features/marketplace/02-messaging.md)
     */
    public function findUnansweredOf(Player $initiator, Player $recipient): null|Conversation
    {
        return $this->entityManager->getRepository(Conversation::class)
            ->findOneBy([
                'initiator' => $initiator,
                'recipient' => $recipient,
                'status' => [ConversationStatus::Pending, ConversationStatus::Ignored],
            ], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }

    public function findDirectBetween(Player $playerA, Player $playerB): null|Conversation
    {
        $qb = $this->entityManager->createQueryBuilder();

        $conversations = $qb->select('c')
            ->from(Conversation::class, 'c')
            ->where('((c.initiator = :playerA AND c.recipient = :playerB) OR (c.initiator = :playerB AND c.recipient = :playerA))')
            ->andWhere('c.sellSwapListItem IS NULL')
            ->andWhere('c.status IN (:statuses)')
            ->setParameter('playerA', $playerA)
            ->setParameter('playerB', $playerB)
            ->setParameter('statuses', [ConversationStatus::Accepted, ConversationStatus::Pending, ConversationStatus::Ignored])
            ->orderBy('c.lastMessageAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $conversations[0] ?? null;
    }

    public function findAcceptedBetween(Player $playerA, Player $playerB): null|Conversation
    {
        $qb = $this->entityManager->createQueryBuilder();

        $conversations = $qb->select('c')
            ->from(Conversation::class, 'c')
            ->where('((c.initiator = :playerA AND c.recipient = :playerB) OR (c.initiator = :playerB AND c.recipient = :playerA))')
            ->andWhere('c.status = :status')
            ->setParameter('playerA', $playerA)
            ->setParameter('playerB', $playerB)
            ->setParameter('status', ConversationStatus::Accepted)
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $conversations[0] ?? null;
    }

    /**
     * Every chat about these listings, whatever its state - in one statement.
     *
     * @param array<SellSwapListItem> $sellSwapListItems
     * @return list<Conversation> in the order of the listings
     */
    public function findAllByListItems(array $sellSwapListItems): array
    {
        if ($sellSwapListItems === []) {
            return [];
        }

        $ids = array_map(static fn (SellSwapListItem $item): string => $item->id->toString(), array_values($sellSwapListItems));

        /** @var list<Conversation> $conversations */
        $conversations = $this->entityManager->createQueryBuilder()
            ->select('conversation')
            ->from(Conversation::class, 'conversation')
            ->where('AMONG_UUIDS(IDENTITY(conversation.sellSwapListItem), :ids) = true')
            ->setParameter('ids', AmongUuidsFunction::listOf($ids))
            ->orderBy('conversation.id', 'ASC')
            ->getQuery()
            ->getResult();

        $order = array_flip($ids);
        usort($conversations, static fn (Conversation $a, Conversation $b): int => ($order[$a->sellSwapListItem?->id->toString() ?? ''] ?? 0) <=> ($order[$b->sellSwapListItem?->id->toString() ?? ''] ?? 0));

        return $conversations;
    }

    public function findActiveByPlayersAndListing(Player $playerA, Player $playerB, SellSwapListItem $sellSwapListItem): null|Conversation
    {
        $qb = $this->entityManager->createQueryBuilder();

        $conversations = $qb->select('c')
            ->from(Conversation::class, 'c')
            ->where('((c.initiator = :playerA AND c.recipient = :playerB) OR (c.initiator = :playerB AND c.recipient = :playerA))')
            ->andWhere('c.sellSwapListItem = :sellSwapListItem')
            ->andWhere('c.status IN (:statuses)')
            ->setParameter('playerA', $playerA)
            ->setParameter('playerB', $playerB)
            ->setParameter('sellSwapListItem', $sellSwapListItem)
            ->setParameter('statuses', [ConversationStatus::Pending, ConversationStatus::Accepted, ConversationStatus::Ignored])
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $conversations[0] ?? null;
    }
}
