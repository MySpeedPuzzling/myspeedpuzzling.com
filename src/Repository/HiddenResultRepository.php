<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\HiddenResult;
use SpeedPuzzling\Web\Exceptions\HiddenResultNotFound;

readonly final class HiddenResultRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $hiddenResultId): null|HiddenResult
    {
        if (!Uuid::isValid($hiddenResultId)) {
            return null;
        }

        return $this->entityManager->find(HiddenResult::class, $hiddenResultId);
    }

    /**
     * Only its tracker manages a hidden result - anybody else's is "not found", never "not yours".
     *
     * @throws HiddenResultNotFound
     */
    public function getTrackedBy(string $hiddenResultId, string $playerId): HiddenResult
    {
        $hiddenResult = $this->find($hiddenResultId);

        if ($hiddenResult === null || $hiddenResult->isTrackedBy($playerId) === false) {
            throw new HiddenResultNotFound();
        }

        return $hiddenResult;
    }

    /**
     * Whether any waiting row keeps the new puzzle secret (docs/features/hidden-results.md §18).
     */
    public function isPuzzleSecrecyKept(string $puzzleId): bool
    {
        if (!Uuid::isValid($puzzleId)) {
            return false;
        }

        return $this->entityManager->createQueryBuilder()
            ->select('COUNT(hidden_result.id)')
            ->from(HiddenResult::class, 'hidden_result')
            ->where('hidden_result.puzzle = :puzzleId')
            ->andWhere('hidden_result.keepsPuzzleSecret = true')
            ->setParameter('puzzleId', $puzzleId)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /**
     * The player's waiting row that keeps the new puzzle secret (docs/features/hidden-results.md §18), if any.
     */
    public function puzzleSecrecyKeptBy(string $playerId, string $puzzleId): null|HiddenResult
    {
        if (!Uuid::isValid($playerId) || !Uuid::isValid($puzzleId)) {
            return null;
        }

        /** @var null|HiddenResult $row */
        $row = $this->entityManager->createQueryBuilder()
            ->select('hidden_result')
            ->from(HiddenResult::class, 'hidden_result')
            ->where('hidden_result.player = :playerId')
            ->andWhere('hidden_result.puzzle = :puzzleId')
            ->andWhere('hidden_result.keepsPuzzleSecret = true')
            ->setParameter('playerId', $playerId)
            ->setParameter('puzzleId', $puzzleId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $row;
    }

    /**
     * @return list<HiddenResult>
     */
    public function trackedBy(string $playerId): array
    {
        if (!Uuid::isValid($playerId)) {
            return [];
        }

        /** @var list<HiddenResult> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('hidden_result')
            ->from(HiddenResult::class, 'hidden_result')
            ->where('hidden_result.player = :playerId')
            ->setParameter('playerId', $playerId)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<HiddenResult>
     */
    public function ofPuzzle(string $puzzleId): array
    {
        if (!Uuid::isValid($puzzleId)) {
            return [];
        }

        /** @var list<HiddenResult> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('hidden_result')
            ->from(HiddenResult::class, 'hidden_result')
            ->where('hidden_result.puzzle = :puzzleId')
            ->setParameter('puzzleId', $puzzleId)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function save(HiddenResult $hiddenResult): void
    {
        $this->entityManager->persist($hiddenResult);
    }

    public function delete(HiddenResult $hiddenResult): void
    {
        $this->entityManager->remove($hiddenResult);
    }
}
