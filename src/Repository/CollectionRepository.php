<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;

readonly final class CollectionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    public function get(string $collectionId): Collection
    {
        if (!Uuid::isValid($collectionId)) {
            throw new CollectionNotFound();
        }

        $collection = $this->entityManager->find(Collection::class, $collectionId);

        if ($collection === null) {
            throw new CollectionNotFound();
        }

        return $collection;
    }

    /**
     * Read again, for a handler that waited for the collection's IdLock: what it loaded before may have changed since
     */
    public function refresh(Collection $collection): void
    {
        $this->entityManager->refresh($collection);
    }

    /**
     * A collection of this player - somebody else's id is "not found", like an unknown one. Null = the system collection.
     *
     * @throws CollectionNotFound
     */
    public function getOwnedBy(null|string $collectionId, Player $player): null|Collection
    {
        if ($collectionId === null) {
            return null;
        }

        $collection = $this->get($collectionId);

        if ($collection->player->id->equals($player->id) === false) {
            throw new CollectionNotFound();
        }

        return $collection;
    }

    /**
     * The places of all custom collections of a player (CollectionOrder); one not named loses the place it had.
     *
     * Native SQL on purpose - a genuine bulk operation: an order is about every collection at once (a player may have
     * dozens), and entities would be one UPDATE each on every drop of a row. `player_id` is the check that an id is the
     * player's own. Collections loaded before keep their old `position` in memory - nothing in this message loads any.
     *
     * @param array<string, int> $positions collection id => place
     */
    public function arrange(Player $player, array $positions): void
    {
        $this->entityManager->getConnection()->executeStatement(
            <<<SQL
UPDATE collection
SET position = arranged.position
FROM (
    SELECT own.id, named.position
    FROM collection own
    LEFT JOIN unnest(CAST(:ids AS uuid[]), CAST(:positions AS int[])) AS named(id, position) ON named.id = own.id
    WHERE own.player_id = :playerId
) arranged
WHERE collection.id = arranged.id AND collection.position IS DISTINCT FROM arranged.position
SQL,
            [
                'playerId' => $player->id->toString(),
                // Uuids and numbers only, nothing to quote in an array literal
                'ids' => '{' . implode(',', array_keys($positions)) . '}',
                'positions' => '{' . implode(',', $positions) . '}',
            ],
        );
    }

    public function save(Collection $collection): void
    {
        $this->entityManager->persist($collection);
    }

    public function delete(Collection $collection): void
    {
        $this->entityManager->remove($collection);
    }

    public function findByNameAndPlayer(string $name, string $playerId): null|Collection
    {
        if (!Uuid::isValid($playerId)) {
            return null;
        }

        /** @var Collection|null $result */
        $result = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Collection::class, 'c')
            ->where('c.name = :name')
            ->andWhere('c.player = :playerId')
            ->setParameter('name', $name)
            ->setParameter('playerId', $playerId)
            ->getQuery()
            ->getOneOrNullResult();

        return $result;
    }
}
