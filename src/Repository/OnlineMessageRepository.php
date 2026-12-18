<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineMessage;
use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;
use SpeedPuzzling\Web\Value\OnlineMessageChannel;

readonly final class OnlineMessageRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $messageId): null|OnlineMessage
    {
        if (Uuid::isValid($messageId) === false) {
            return null;
        }

        return $this->entityManager->find(OnlineMessage::class, strtolower($messageId));
    }

    /**
     * @throws OnlineMessageNotFound
     */
    public function getOfRound(string $roundId, string $messageId): OnlineMessage
    {
        $message = $this->find($messageId);

        if ($message === null || $message->round->id->toString() !== strtolower($roundId)) {
            throw new OnlineMessageNotFound();
        }

        return $message;
    }

    /**
     * A participant's messages to the hosts in a round that arrived since the moment - the limits of SendOnlineMessageToHosts
     */
    public function countToHostsSince(string $participantId, string $roundId, null|DateTimeImmutable $since): int
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('COUNT(message.id)')
            ->from(OnlineMessage::class, 'message')
            ->where('message.participant = :participantId')
            ->andWhere('message.round = :roundId')
            ->andWhere('message.channel = :channel')
            ->setParameter('participantId', strtolower($participantId))
            ->setParameter('roundId', strtolower($roundId))
            ->setParameter('channel', OnlineMessageChannel::ToHosts);

        if ($since !== null) {
            $builder->andWhere('message.receivedAt >= :since')->setParameter('since', $since);
        }

        return (int) $builder->getQuery()->getSingleScalarResult();
    }

    /**
     * The number of the round's next message to everybody (or a reply to one) - asked under OnlineMessage::lockKeyOfRound() only
     */
    public function nextSeqOfRound(string $roundId): int
    {
        $last = $this->entityManager->createQueryBuilder()
            ->select('MAX(message.seq)')
            ->from(OnlineMessage::class, 'message')
            ->where('message.round = :roundId')
            ->setParameter('roundId', strtolower($roundId))
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $last + 1;
    }

    /**
     * The number of a lounge's next chat message - asked under LoungeLock only
     */
    public function nextSeqOfScope(string $scope): int
    {
        $last = $this->entityManager->createQueryBuilder()
            ->select('MAX(message.scopeSeq)')
            ->from(OnlineMessage::class, 'message')
            ->where('message.scope = :scope')
            ->setParameter('scope', $scope)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $last + 1;
    }

    /**
     * When the participant last wrote in the lounge - the chat's pace (one per 2 s, slow 30 s)
     */
    public function lastLoungeMessageAt(string $scope, string $participantId): null|DateTimeImmutable
    {
        $last = $this->entityManager->createQueryBuilder()
            ->select('MAX(message.receivedAt)')
            ->from(OnlineMessage::class, 'message')
            ->where('message.scope = :scope')
            ->andWhere('message.participant = :participantId')
            ->andWhere('message.channel = :channel')
            ->setParameter('scope', $scope)
            ->setParameter('participantId', strtolower($participantId))
            ->setParameter('channel', OnlineMessageChannel::Lounge)
            ->getQuery()
            ->getSingleScalarResult();

        return is_string($last) ? new DateTimeImmutable($last) : null;
    }

    /**
     * @throws OnlineMessageNotFound
     */
    public function getLoungeMessage(string $competitionId, string $messageId): OnlineMessage
    {
        $message = $this->find($messageId);

        if ($message === null || $message->channel !== OnlineMessageChannel::Lounge || $message->competition->id->toString() !== strtolower($competitionId)) {
            throw new OnlineMessageNotFound();
        }

        return $message;
    }

    /**
     * The messages to the hosts and in the lounge written through these participants' links - account deletion
     *
     * @param list<string> $participantIds
     * @return list<OnlineMessage>
     */
    public function toHostsOfParticipants(array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<OnlineMessage> $messages */
        $messages = $this->entityManager->createQueryBuilder()
            ->select('message')
            ->from(OnlineMessage::class, 'message')
            ->where('message.participant IN (:participantIds)')
            ->andWhere('message.channel IN (:channels)')
            ->setParameter('participantIds', array_map(strtolower(...), $participantIds))
            ->setParameter('channels', [OnlineMessageChannel::ToHosts->value, OnlineMessageChannel::Lounge->value])
            ->getQuery()
            ->getResult();

        return $messages;
    }

    /**
     * The prune (PruneOnlineMessages): a genuine bulk delete of every message that arrived before the moment - nothing
     * references a message
     */
    public function deleteReceivedBefore(DateTimeImmutable $before): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->delete(OnlineMessage::class, 'message')
            ->where('message.receivedAt < :before')
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();
    }

    public function save(OnlineMessage $message): void
    {
        $this->entityManager->persist($message);
    }

    public function delete(OnlineMessage $message): void
    {
        $this->entityManager->remove($message);
    }
}
