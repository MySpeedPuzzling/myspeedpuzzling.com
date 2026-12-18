<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\RoundUnofficialResult;
use SpeedPuzzling\Web\Exceptions\UnofficialResultNotFound;

readonly final class RoundUnofficialResultRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * One of the round's unofficial results - anything else (another round's, none) is not found
     *
     * @throws UnofficialResultNotFound
     */
    public function getOfRound(string $roundId, string $resultId): RoundUnofficialResult
    {
        $result = Uuid::isValid($resultId) ? $this->entityManager->find(RoundUnofficialResult::class, strtolower($resultId)) : null;

        if ($result === null || $result->round->id->toString() !== strtolower($roundId)) {
            throw new UnofficialResultNotFound();
        }

        return $result;
    }

    /**
     * @return list<RoundUnofficialResult>
     */
    public function ofRound(string $roundId): array
    {
        /** @var list<RoundUnofficialResult> $results */
        $results = $this->entityManager->createQueryBuilder()
            ->select('result')
            ->from(RoundUnofficialResult::class, 'result')
            ->where('result.round = :roundId')
            ->setParameter('roundId', strtolower($roundId))
            ->orderBy('result.createdAt')
            ->getQuery()
            ->getResult();

        return $results;
    }

    /**
     * Every row naming the account: sent by the player, or a host's picked from the list (DeletePlayerHandler)
     *
     * @return list<RoundUnofficialResult>
     */
    public function ofPlayer(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        /** @var list<RoundUnofficialResult> $results */
        $results = $this->entityManager->createQueryBuilder()
            ->select('result')
            ->from(RoundUnofficialResult::class, 'result')
            ->where('result.player = :playerId')
            ->setParameter('playerId', strtolower($playerId))
            ->getQuery()
            ->getResult();

        return $results;
    }

    /**
     * @param list<string> $ids
     * @return list<RoundUnofficialResult>
     */
    public function byIds(array $ids): array
    {
        $ids = array_values(array_filter(array_map(strtolower(...), $ids), Uuid::isValid(...)));

        if ($ids === []) {
            return [];
        }

        /** @var list<RoundUnofficialResult> $results */
        $results = $this->entityManager->createQueryBuilder()
            ->select('result')
            ->from(RoundUnofficialResult::class, 'result')
            ->where('result.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        return $results;
    }

    public function save(RoundUnofficialResult $result): void
    {
        $this->entityManager->persist($result);
    }

    public function delete(RoundUnofficialResult $result): void
    {
        $this->entityManager->remove($result);
    }
}
