<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\LentPuzzle;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;

readonly final class LentPuzzleRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws LentPuzzleNotFound
     */
    public function get(string $lentPuzzleId): LentPuzzle
    {
        if (!Uuid::isValid($lentPuzzleId)) {
            throw new LentPuzzleNotFound();
        }

        $lentPuzzle = $this->entityManager->find(LentPuzzle::class, $lentPuzzleId);

        if ($lentPuzzle === null) {
            throw new LentPuzzleNotFound();
        }

        return $lentPuzzle;
    }

    /**
     * Several loans in one statement, with who has them and whose they are - ids that do not exist (any more), or are no UUID,
     * are left out.
     *
     * @param list<string> $lentPuzzleIds
     * @return array<string, LentPuzzle> keyed by the (lower-case) id
     */
    public function findByIds(array $lentPuzzleIds): array
    {
        return self::byId($this->queryByIds($lentPuzzleIds)->getResult());
    }

    /**
     * findByIds() as they are in the database now, like getNow().
     *
     * @param list<string> $lentPuzzleIds
     * @return array<string, LentPuzzle> keyed by the (lower-case) id
     */
    public function findByIdsNow(array $lentPuzzleIds): array
    {
        return self::byId($this->queryByIds($lentPuzzleIds)->setHint(Query::HINT_REFRESH, true)->getResult());
    }

    /**
     * As it is in the database now, also when it was loaded before - for a write that waited for somebody else's.
     *
     * @throws LentPuzzleNotFound returned meanwhile
     */
    public function getNow(string $lentPuzzleId): LentPuzzle
    {
        if (!Uuid::isValid($lentPuzzleId)) {
            throw new LentPuzzleNotFound();
        }

        $lentPuzzle = $this->entityManager->createQueryBuilder()
            ->select('lentPuzzle')
            ->from(LentPuzzle::class, 'lentPuzzle')
            ->where('lentPuzzle.id = :id')
            ->setParameter('id', $lentPuzzleId)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $lentPuzzle instanceof LentPuzzle ? $lentPuzzle : throw new LentPuzzleNotFound();
    }

    public function findByOwnerAndPuzzle(Player $owner, Puzzle $puzzle): null|LentPuzzle
    {
        return $this->entityManager->getRepository(LentPuzzle::class)
            ->findOneBy([
                'ownerPlayer' => $owner,
                'puzzle' => $puzzle,
            ]);
    }

    /**
     * The owner's loans of these puzzles, keyed by puzzle id - in one statement.
     *
     * @param list<string> $puzzleIds
     * @return array<string, LentPuzzle>
     */
    public function findByOwnerAndPuzzles(Player $owner, array $puzzleIds): array
    {
        return $this->findOfPuzzles('lentPuzzle.ownerPlayer = :owner', ['owner' => $owner->id->toString()], $puzzleIds);
    }

    /**
     * The same of an owner without an account, only what this player holds: a typed name is a note of whoever wrote it, two
     * players with a "Mum" each have two people in mind.
     *
     * @param list<string> $puzzleIds
     * @return array<string, LentPuzzle>
     */
    public function findByOwnerNameHeldBy(Player $holder, string $ownerName, array $puzzleIds): array
    {
        return $this->findOfPuzzles(
            'lentPuzzle.ownerName = :owner AND lentPuzzle.currentHolderPlayer = :heldBy',
            ['owner' => $ownerName, 'heldBy' => $holder->id->toString()],
            $puzzleIds,
        );
    }

    /**
     * As it is in the database now, like getNow() - asked under ClubLoanLock.
     */
    public function findByOrganizationAndPuzzleNow(Organization $organization, Puzzle $puzzle): null|LentPuzzle
    {
        $lentPuzzle = $this->entityManager->createQueryBuilder()
            ->select('lentPuzzle')
            ->from(LentPuzzle::class, 'lentPuzzle')
            ->where('lentPuzzle.organization = :organization')
            ->andWhere('lentPuzzle.puzzle = :puzzle')
            ->setParameter('organization', $organization)
            ->setParameter('puzzle', $puzzle)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $lentPuzzle instanceof LentPuzzle ? $lentPuzzle : null;
    }

    /**
     * Has the organization a puzzle lent to somebody without an account, typed like this?
     */
    public function isLentToName(Organization $organization, string $name): bool
    {
        return $this->entityManager->createQueryBuilder()
            ->select('COUNT(lentPuzzle.id)')
            ->from(LentPuzzle::class, 'lentPuzzle')
            ->where('lentPuzzle.organization = :organization')
            ->andWhere('lentPuzzle.currentHolderPlayer IS NULL')
            ->andWhere('TRIM(lentPuzzle.currentHolderName) = :name')
            ->setParameter('organization', $organization)
            ->setParameter('name', $name)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    public function countByOwner(string $ownerId): int
    {
        return $this->entityManager->getRepository(LentPuzzle::class)
            ->count([
                'ownerPlayer' => $ownerId,
            ]);
    }

    public function countByHolder(string $holderId): int
    {
        return $this->entityManager->getRepository(LentPuzzle::class)
            ->count([
                'currentHolderPlayer' => $holderId,
            ]);
    }

    public function save(LentPuzzle $lentPuzzle): void
    {
        $this->entityManager->persist($lentPuzzle);
    }

    public function delete(LentPuzzle $lentPuzzle): void
    {
        $this->entityManager->remove($lentPuzzle);
    }

    /**
     * @param list<string> $lentPuzzleIds
     * @return Query<mixed, mixed>
     */
    private function queryByIds(array $lentPuzzleIds): Query
    {
        return $this->entityManager->createQueryBuilder()
            ->select('lentPuzzle', 'holder', 'owner')
            ->from(LentPuzzle::class, 'lentPuzzle')
            ->leftJoin('lentPuzzle.currentHolderPlayer', 'holder')
            ->leftJoin('lentPuzzle.ownerPlayer', 'owner')
            ->where('AMONG_UUIDS(lentPuzzle.id, :ids) = true')
            ->setParameter('ids', AmongUuidsFunction::listOf($lentPuzzleIds))
            ->getQuery();
    }

    /**
     * @param array<string, string> $parameters of the condition
     * @param list<string> $puzzleIds
     * @return array<string, LentPuzzle>
     */
    private function findOfPuzzles(string $whose, array $parameters, array $puzzleIds): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('lentPuzzle', 'holder')
            ->from(LentPuzzle::class, 'lentPuzzle')
            ->leftJoin('lentPuzzle.currentHolderPlayer', 'holder')
            ->where($whose)
            ->andWhere('AMONG_UUIDS(IDENTITY(lentPuzzle.puzzle), :puzzleIds) = true')
            ->setParameter('puzzleIds', AmongUuidsFunction::listOf($puzzleIds));

        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        /** @var list<LentPuzzle> $loans */
        $loans = $query->getQuery()->getResult();

        $byPuzzle = [];

        foreach ($loans as $loan) {
            $byPuzzle[$loan->puzzle->id->toString()] = $loan;
        }

        return $byPuzzle;
    }

    /**
     * @return array<string, LentPuzzle>
     */
    private static function byId(mixed $loans): array
    {
        assert(is_array($loans));
        $byId = [];

        foreach ($loans as $loan) {
            assert($loan instanceof LentPuzzle);
            $byId[strtolower($loan->id->toString())] = $loan;
        }

        return $byId;
    }
}
