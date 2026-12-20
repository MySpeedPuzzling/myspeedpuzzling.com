<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRequest;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRequestNotFound;
use SpeedPuzzling\Web\Value\OnlineAdvanceRequestStatus;

/**
 * Names typed at a round's private address for solving in advance (docs/features/online-competitions/venue-parts.md §7)
 */
readonly final class OnlineAdvanceRequestRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws OnlineAdvanceRequestNotFound also for a request of another round
     */
    public function getOfRound(string $roundId, string $requestId): OnlineAdvanceRequest
    {
        $request = Uuid::isValid($requestId) ? $this->entityManager->find(OnlineAdvanceRequest::class, strtolower($requestId)) : null;

        if ($request === null || $request->round->id->toString() !== strtolower($roundId)) {
            throw new OnlineAdvanceRequestNotFound();
        }

        return $request;
    }

    public function findByWaitToken(string $waitToken): null|OnlineAdvanceRequest
    {
        return $this->entityManager->getRepository(OnlineAdvanceRequest::class)->findOneBy(['waitToken' => $waitToken]);
    }

    /**
     * @return list<OnlineAdvanceRequest> waiting for a host, the oldest first
     */
    public function pendingOfRound(string $roundId): array
    {
        if (!Uuid::isValid($roundId)) {
            return [];
        }

        return $this->entityManager->getRepository(OnlineAdvanceRequest::class)->findBy(
            ['round' => strtolower($roundId), 'status' => OnlineAdvanceRequestStatus::Pending],
            ['createdAt' => 'ASC', 'id' => 'ASC'],
        );
    }

    /**
     * @return list<OnlineAdvanceRequest>
     */
    public function ofPlayer(string $playerId): array
    {
        return $this->entityManager->getRepository(OnlineAdvanceRequest::class)->findBy(['player' => strtolower($playerId)]);
    }

    /**
     * Requests of rounds whose names are needed no more: made before the moment
     *
     * @return list<OnlineAdvanceRequest>
     */
    public function createdBefore(DateTimeImmutable $before, int $limit): array
    {
        /** @var list<OnlineAdvanceRequest> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('request')
            ->from(OnlineAdvanceRequest::class, 'request')
            ->where('request.createdAt < :before')
            ->setParameter('before', $before)
            ->orderBy('request.createdAt')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $requests;
    }

    public function save(OnlineAdvanceRequest $request): void
    {
        $this->entityManager->persist($request);
    }

    public function delete(OnlineAdvanceRequest $request): void
    {
        $this->entityManager->remove($request);
    }
}
