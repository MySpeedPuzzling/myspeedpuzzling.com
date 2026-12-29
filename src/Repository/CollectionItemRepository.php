<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Value\CollectionType;

readonly final class CollectionItemRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws CollectionItemNotFound
     */
    public function get(string $collectionItemId): CollectionItem
    {
        if (!Uuid::isValid($collectionItemId)) {
            throw new CollectionItemNotFound();
        }

        $collectionItem = $this->entityManager->find(CollectionItem::class, $collectionItemId);

        if ($collectionItem === null) {
            throw new CollectionItemNotFound();
        }

        return $collectionItem;
    }

    /**
     * @return array<CollectionItem>
     */
    public function findByCollectionAndPlayer(null|Collection $collection, Player $player): array
    {
        return $this->entityManager->getRepository(CollectionItem::class)
            ->findBy([
                'collection' => $collection,
                'player' => $player,
            ]);
    }

    /**
     * @return array<CollectionItem>
     */
    public function findByPlayerAndPuzzle(string $playerId, string $puzzleId): array
    {
        return $this->entityManager->getRepository(CollectionItem::class)
            ->findBy([
                'player' => $playerId,
                'puzzle' => $puzzleId,
            ]);
    }

    /**
     * The player's items of a puzzle that say they have it at home (OwnedCollectionItem), the collections loaded along.
     *
     * @return list<CollectionItem>
     */
    public function findOwnedByPlayerAndPuzzle(string $playerId, string $puzzleId): array
    {
        /** @var list<CollectionItem> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item', 'collection')
            ->from(CollectionItem::class, 'item')
            ->leftJoin('item.collection', 'collection')
            ->where('item.player = :player')
            ->andWhere('item.puzzle = :puzzle')
            ->setParameter('player', $playerId)
            ->setParameter('puzzle', $puzzleId)
            ->getQuery()
            ->getResult();

        return self::owned($items);
    }

    public function findByCollectionPlayerAndPuzzle(null|Collection $collection, Player $player, Puzzle $puzzle): null|CollectionItem
    {
        return $this->entityManager->getRepository(CollectionItem::class)
            ->findOneBy([
                'collection' => $collection,
                'player' => $player,
                'puzzle' => $puzzle,
            ]);
    }

    /**
     * Items of one collection (null = the system collection) among the given puzzles, with their puzzle loaded - one
     * statement for a whole selection. Ids that are not valid UUIDs are left out.
     *
     * @param array<string> $puzzleIds
     * @return array<string, CollectionItem> keyed by puzzle id
     */
    public function findByCollectionPlayerAndPuzzles(null|Collection $collection, Player $player, array $puzzleIds): array
    {
        $puzzleIds = array_values(array_filter($puzzleIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($puzzleIds === []) {
            return [];
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('item', 'puzzle')
            ->from(CollectionItem::class, 'item')
            ->join('item.puzzle', 'puzzle')
            ->where('item.player = :player')
            ->andWhere('AMONG_UUIDS(puzzle.id, :puzzleIds) = true')
            ->setParameter('player', $player->id->toString())
            ->setParameter('puzzleIds', AmongUuidsFunction::listOf($puzzleIds))
            // The order they were added in: copies of two added in the same second keep it
            ->orderBy('item.id');

        if ($collection === null) {
            $queryBuilder->andWhere('item.collection IS NULL');
        } else {
            $queryBuilder->andWhere('item.collection = :collection')
                ->setParameter('collection', $collection->id->toString());
        }

        /** @var array<CollectionItem> $items */
        $items = $queryBuilder->getQuery()->getResult();

        $byPuzzle = [];
        foreach ($items as $item) {
            $byPuzzle[$item->puzzle->id->toString()] = $item;
        }

        return $byPuzzle;
    }

    /**
     * The player's items of the selected puzzles in one collection (null = the system collection), by player id - the
     * bulk "Set a field…" loads nothing else (docs/features/collections/home-collection/README.md "Owner tools"). One
     * statement; an id of another player's collection simply finds nothing.
     *
     * @param list<string> $puzzleIds
     * @return list<CollectionItem>
     */
    public function findOfPlayerInCollection(string $playerId, null|string $collectionId, array $puzzleIds): array
    {
        $puzzleIds = array_values(array_filter($puzzleIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($puzzleIds === [] || Uuid::isValid($playerId) === false || ($collectionId !== null && Uuid::isValid($collectionId) === false)) {
            return [];
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('item')
            ->from(CollectionItem::class, 'item')
            ->where('item.player = :player')
            ->andWhere('item.puzzle IN (:puzzleIds)')
            ->setParameter('player', $playerId)
            ->setParameter('puzzleIds', $puzzleIds, ArrayParameterType::STRING);

        if ($collectionId === null) {
            $queryBuilder->andWhere('item.collection IS NULL');
        } else {
            $queryBuilder->andWhere('item.collection = :collection')
                ->setParameter('collection', $collectionId);
        }

        /** @var list<CollectionItem> $items */
        $items = $queryBuilder->getQuery()->getResult();

        return $items;
    }

    /**
     * The player's items of the selected puzzles in every collection of their own puzzles, the system one included
     * (docs/features/collections/bulk-actions.md) - never the ones on a list of puzzles they do not (necessarily) have
     * (OwnedCollectionItem). One statement, the collections loaded along.
     *
     * @param list<string> $puzzleIds
     * @return list<CollectionItem>
     */
    public function findOwnedByPlayerAndPuzzles(Player $player, array $puzzleIds): array
    {
        $puzzleIds = array_values(array_filter($puzzleIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($puzzleIds === []) {
            return [];
        }

        /** @var list<CollectionItem> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item', 'puzzle', 'collection')
            ->from(CollectionItem::class, 'item')
            ->join('item.puzzle', 'puzzle')
            ->leftJoin('item.collection', 'collection')
            ->where('item.player = :player')
            ->andWhere('AMONG_UUIDS(IDENTITY(item.puzzle), :puzzleIds) = true')
            ->setParameter('player', $player->id->toString())
            ->setParameter('puzzleIds', AmongUuidsFunction::listOf($puzzleIds))
            ->getQuery()
            ->getResult();

        return self::owned($items);
    }

    /**
     * The items one of the results finished, whatever type their list is of now - the collections and players loaded
     * along. A deleted result is found here only (Services\ToDoItems). Also the items one of them had finished before
     * somebody else added the puzzle once more (CollectionItem::$earlierDoneByResultId).
     *
     * @param list<string> $resultIds
     * @return list<CollectionItem>
     */
    public function findFinishedByResults(array $resultIds): array
    {
        if ($resultIds === []) {
            return [];
        }

        /** @var list<CollectionItem> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item', 'collection', 'player')
            ->from(CollectionItem::class, 'item')
            ->join('item.player', 'player')
            ->leftJoin('item.collection', 'collection')
            ->where('item.doneByResultId IN (:resultIds) OR item.earlierDoneByResultId IN (:resultIds)')
            ->setParameter('resultIds', $resultIds, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return $items;
    }

    /**
     * The players' items of the puzzles on lists of the given types, whether finished or not, the collections and
     * players loaded along.
     *
     * @param list<string> $playerIds
     * @param list<string> $puzzleIds
     * @param list<CollectionType> $types
     * @return list<CollectionItem>
     */
    public function findOnListsOfType(array $playerIds, array $puzzleIds, array $types): array
    {
        if ($playerIds === [] || $puzzleIds === [] || $types === []) {
            return [];
        }

        /** @var list<CollectionItem> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item', 'collection', 'player')
            ->from(CollectionItem::class, 'item')
            ->join('item.player', 'player')
            ->join('item.collection', 'collection')
            ->where('item.player IN (:playerIds)')
            ->andWhere('AMONG_UUIDS(IDENTITY(item.puzzle), :puzzleIds) = true')
            ->andWhere('collection.type IN (:types)')
            ->setParameter('playerIds', $playerIds, ArrayParameterType::STRING)
            ->setParameter('puzzleIds', AmongUuidsFunction::listOf($puzzleIds))
            ->setParameter('types', array_map(static fn (CollectionType $type): string => $type->value, $types), ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return $items;
    }

    /**
     * @param list<CollectionItem> $items
     * @return list<CollectionItem>
     */
    private static function owned(array $items): array
    {
        return array_values(array_filter($items, static fn (CollectionItem $item): bool => $item->countsAsOwned()));
    }

    public function countByCollection(null|Collection $collection, Player $player): int
    {
        return $this->entityManager->getRepository(CollectionItem::class)
            ->count([
                'collection' => $collection,
                'player' => $player,
            ]);
    }

    public function save(CollectionItem $collectionItem): void
    {
        $this->entityManager->persist($collectionItem);
    }

    public function delete(CollectionItem $collectionItem): void
    {
        $this->entityManager->remove($collectionItem);
    }
}
