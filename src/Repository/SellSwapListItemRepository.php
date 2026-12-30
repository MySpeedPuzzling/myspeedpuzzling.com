<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\SellSwapListItemBoxPuzzle;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Value\OfferOfPuzzle;
use SpeedPuzzling\Web\Value\OffersOfPuzzles;

readonly final class SellSwapListItemRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws SellSwapListItemNotFound
     */
    public function get(string $sellSwapListItemId): SellSwapListItem
    {
        if (!Uuid::isValid($sellSwapListItemId)) {
            throw new SellSwapListItemNotFound();
        }

        $sellSwapListItem = $this->entityManager->find(SellSwapListItem::class, $sellSwapListItemId);

        if ($sellSwapListItem === null) {
            throw new SellSwapListItemNotFound();
        }

        return $sellSwapListItem;
    }

    /**
     * For a handler that holds the seller's lock (SellerOffersLock): the offer was loaded before the request waited, by
     * the controller, and may be sold, taken off or reserved by now.
     *
     * @throws SellSwapListItemNotFound
     */
    public function getAsStoredNow(string $sellSwapListItemId): SellSwapListItem
    {
        if (Uuid::isValid($sellSwapListItemId) === false) {
            throw new SellSwapListItemNotFound();
        }

        $offer = $this->entityManager
            ->createQuery('SELECT item FROM ' . SellSwapListItem::class . ' item WHERE item.id = :id')
            ->setParameter('id', $sellSwapListItemId)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $offer instanceof SellSwapListItem ? $offer : throw new SellSwapListItemNotFound();
    }

    /**
     * Whose offer it is, without loading it: for the lock that comes first.
     */
    public function sellerIdOf(string $sellSwapListItemId): null|string
    {
        if (Uuid::isValid($sellSwapListItemId) === false) {
            return null;
        }

        /** @var list<string> $ids */
        $ids = $this->entityManager
            ->createQuery('SELECT IDENTITY(item.player) FROM ' . SellSwapListItem::class . ' item WHERE item.id = :id')
            ->setParameter('id', $sellSwapListItemId)
            ->getSingleColumnResult();

        return $ids[0] ?? null;
    }

    /**
     * Everybody who offers one of these puzzles, alone or in a box. Nothing is loaded: for the lock that comes first.
     *
     * @param list<string> $puzzleIds
     * @return list<string>
     */
    public function sellerIdsOf(array $puzzleIds): array
    {
        $puzzleIds = AmongUuidsFunction::listOf($puzzleIds);

        /** @var list<string> $ofFirstPuzzle */
        $ofFirstPuzzle = $this->entityManager
            ->createQuery('SELECT DISTINCT IDENTITY(item.player) FROM ' . SellSwapListItem::class . ' item WHERE AMONG_UUIDS(IDENTITY(item.puzzle), :puzzleIds) = true')
            ->setParameter('puzzleIds', $puzzleIds)
            ->getSingleColumnResult();

        /** @var list<string> $ofOtherPuzzles */
        $ofOtherPuzzles = $this->entityManager
            ->createQuery('SELECT DISTINCT IDENTITY(item.player) FROM ' . SellSwapListItemBoxPuzzle::class . ' place JOIN place.listing item WHERE AMONG_UUIDS(IDENTITY(place.puzzle), :puzzleIds) = true')
            ->setParameter('puzzleIds', $puzzleIds)
            ->getSingleColumnResult();

        return array_values(array_unique([...$ofFirstPuzzle, ...$ofOtherPuzzles]));
    }

    /**
     * Several listings in one query - ids that do not exist (any more), or are no UUID, are left out.
     *
     * @param list<string> $sellSwapListItemIds
     * @return list<SellSwapListItem>
     */
    public function findMany(array $sellSwapListItemIds): array
    {
        $ids = [];

        foreach ($sellSwapListItemIds as $sellSwapListItemId) {
            if (Uuid::isValid($sellSwapListItemId)) {
                $ids[strtolower($sellSwapListItemId)] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        /** @var list<SellSwapListItem> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(SellSwapListItem::class, 'i')
            ->where('i.id IN (:ids)')
            ->setParameter('ids', array_keys($ids))
            ->getQuery()
            ->getResult();

        return $items;
    }

    /**
     * "The offer of this puzzle": alone, else the oldest box it is in (OffersOfPuzzles::chosen()).
     */
    public function findByPlayerAndPuzzle(Player $player, Puzzle $puzzle): null|SellSwapListItem
    {
        return $this->findByPlayerAndPuzzles($player, [$puzzle->id->toString()])->chosen()[0] ?? null;
    }

    /**
     * Every offer the player has of the selected puzzles, alone or in a box (docs/features/collections/bulk-actions.md),
     * as the database has them now.
     *
     * @param list<string> $puzzleIds
     */
    public function findByPlayerAndPuzzles(Player $player, array $puzzleIds): OffersOfPuzzles
    {
        $puzzleIds = array_values(array_filter($puzzleIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($puzzleIds === []) {
            return new OffersOfPuzzles([]);
        }

        /** @var array<SellSwapListItem> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item', 'puzzle')
            ->from(SellSwapListItem::class, 'item')
            ->join('item.puzzle', 'puzzle')
            ->where('item.player = :player')
            ->andWhere('AMONG_UUIDS(IDENTITY(item.puzzle), :puzzleIds) = true')
            ->setParameter('player', $player->id->toString())
            ->setParameter('puzzleIds', AmongUuidsFunction::listOf($puzzleIds))
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        /** @var array<SellSwapListItemBoxPuzzle> $places */
        $places = $this->entityManager->createQueryBuilder()
            ->select('place', 'item', 'puzzle')
            ->from(SellSwapListItemBoxPuzzle::class, 'place')
            ->join('place.listing', 'item')
            ->join('place.puzzle', 'puzzle')
            ->where('item.player = :player')
            ->andWhere('AMONG_UUIDS(IDENTITY(place.puzzle), :puzzleIds) = true')
            ->setParameter('player', $player->id->toString())
            ->setParameter('puzzleIds', AmongUuidsFunction::listOf($puzzleIds))
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return new OffersOfPuzzles([
            ...array_values(array_map(static fn (SellSwapListItem $item): OfferOfPuzzle => new OfferOfPuzzle($item->puzzle, $item), $items)),
            ...array_values(array_map(static fn (SellSwapListItemBoxPuzzle $place): OfferOfPuzzle => new OfferOfPuzzle($place->puzzle, $place->listing), $places)),
        ]);
    }

    /**
     * Everybody's offers of these puzzles alone, and of a whole box that begins with one of them. The other puzzles of a
     * box: SellSwapListItemBoxPuzzleRepository::ofPuzzles()
     *
     * @param array<Puzzle> $puzzles
     * @return list<SellSwapListItem>
     */
    public function findOfPuzzles(array $puzzles): array
    {
        return $puzzles === [] ? [] : $this->entityManager->getRepository(SellSwapListItem::class)
            ->findBy(['puzzle' => array_values($puzzles)], ['addedAt' => 'ASC', 'id' => 'ASC']);
    }

    public function countByPlayer(string $playerId): int
    {
        return $this->entityManager->getRepository(SellSwapListItem::class)
            ->count([
                'player' => $playerId,
            ]);
    }

    public function save(SellSwapListItem $sellSwapListItem): void
    {
        $this->entityManager->persist($sellSwapListItem);
    }

    /**
     * With the other puzzles of a box: the database would take them along too, but a place loaded in this unit of work
     * must not point at a deleted offer at a later flush.
     */
    public function delete(SellSwapListItem $sellSwapListItem): void
    {
        if ($sellSwapListItem->isOfWholeBox()) {
            foreach ($this->entityManager->getRepository(SellSwapListItemBoxPuzzle::class)->findBy(['listing' => $sellSwapListItem]) as $place) {
                $this->entityManager->remove($place);
            }
        }

        $this->entityManager->remove($sellSwapListItem);
    }
}
