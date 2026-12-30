<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\LentPuzzle;
use SpeedPuzzling\Web\Entity\LentPuzzleTransfer;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\LentPuzzleTransferNotFound;

readonly final class LentPuzzleTransferRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws LentPuzzleTransferNotFound
     */
    public function get(string $transferId): LentPuzzleTransfer
    {
        $transfer = $this->entityManager->find(LentPuzzleTransfer::class, $transferId);

        if ($transfer === null) {
            throw new LentPuzzleTransferNotFound();
        }

        return $transfer;
    }

    /**
     * The hand-overs of several loans in one statement, none for none. Only their ids: a hand-over in memory still points at its loan, and
     * once that is deleted the next flush of the same request would break.
     *
     * @param list<LentPuzzle> $loans
     * @return array<string, list<string>> loan id => ids of its transfers
     */
    public function idsOfLoans(array $loans): array
    {
        if ($loans === []) {
            return [];
        }

        /** @var list<array{id: UuidInterface, loan: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('transfer.id AS id', 'IDENTITY(transfer.lentPuzzle) AS loan')
            ->from(LentPuzzleTransfer::class, 'transfer')
            ->where('transfer.lentPuzzle IN (:loans)')
            ->setParameter('loans', $loans)
            ->getQuery()
            ->getArrayResult();
        $ids = [];

        foreach ($rows as $row) {
            $ids[$row['loan']][] = $row['id']->toString();
        }

        return $ids;
    }

    /**
     * Ids that do not exist any more are left out.
     *
     * @param list<string> $transferIds
     * @return list<LentPuzzleTransfer>
     */
    public function findByIds(array $transferIds): array
    {
        return $transferIds === [] ? [] : $this->entityManager->getRepository(LentPuzzleTransfer::class)->findBy(['id' => $transferIds]);
    }

    /**
     * What happened last to a puzzle an organization lends: lent, passed on or returned.
     */
    public function latestOfOrganization(Organization $organization, Puzzle $puzzle): null|LentPuzzleTransfer
    {
        return $this->entityManager->getRepository(LentPuzzleTransfer::class)
            ->findOneBy(['organization' => $organization, 'puzzle' => $puzzle], ['transferredAt' => 'DESC', 'id' => 'DESC']);
    }

    /**
     * The hand-overs of an organization to or from somebody without an account, known by the typed name alone.
     *
     * @return list<LentPuzzleTransfer>
     */
    public function ofTypedBorrower(Organization $organization, string $name): array
    {
        /** @var list<LentPuzzleTransfer> $transfers */
        $transfers = $this->entityManager->createQueryBuilder()
            ->select('transfer')
            ->from(LentPuzzleTransfer::class, 'transfer')
            ->where('transfer.organization = :organization')
            ->andWhere('(transfer.toPlayer IS NULL AND TRIM(transfer.toPlayerName) = :name) OR (transfer.fromPlayer IS NULL AND TRIM(transfer.fromPlayerName) = :name)')
            ->setParameter('organization', $organization)
            ->setParameter('name', $name)
            ->getQuery()
            ->getResult();

        return $transfers;
    }

    public function save(LentPuzzleTransfer $transfer): void
    {
        $this->entityManager->persist($transfer);
    }

    public function delete(LentPuzzleTransfer $transfer): void
    {
        $this->entityManager->remove($transfer);
    }
}
