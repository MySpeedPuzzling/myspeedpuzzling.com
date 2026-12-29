<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\PuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestNotFound;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;

readonly final class PuzzleBoxChangeRequestRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws PuzzleBoxChangeRequestNotFound
     */
    public function get(string $changeRequestId): PuzzleBoxChangeRequest
    {
        return (Uuid::isValid($changeRequestId) ? $this->entityManager->find(PuzzleBoxChangeRequest::class, $changeRequestId) : null)
            ?? throw new PuzzleBoxChangeRequestNotFound();
    }

    /**
     * What another transaction committed while this one waited for the puzzles' locks.
     */
    public function refresh(PuzzleBoxChangeRequest $changeRequest): void
    {
        $this->entityManager->refresh($changeRequest);
    }

    public function save(PuzzleBoxChangeRequest $changeRequest): void
    {
        $this->entityManager->persist($changeRequest);
    }

    /**
     * @return list<PuzzleBoxChangeRequest> The oldest first
     */
    public function pending(): array
    {
        return $this->entityManager->getRepository(PuzzleBoxChangeRequest::class)->findBy(['status' => PuzzleReportStatus::Pending], ['submittedAt' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return list<PuzzleBoxChangeRequest> The oldest first
     */
    public function pendingOf(UuidInterface $boxId): array
    {
        return $this->entityManager->getRepository(PuzzleBoxChangeRequest::class)->findBy(
            ['puzzleBoxId' => $boxId, 'status' => PuzzleReportStatus::Pending],
            ['submittedAt' => 'ASC', 'id' => 'ASC'],
        );
    }

    /**
     * @return list<PuzzleBoxChangeRequest>
     */
    public function approvedOf(UuidInterface $boxId): array
    {
        return $this->entityManager->getRepository(PuzzleBoxChangeRequest::class)->findBy(['puzzleBoxId' => $boxId, 'status' => PuzzleReportStatus::Approved]);
    }
}
