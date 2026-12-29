<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PreviouslyOwnedPuzzle;
use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;

/**
 * Write side of the photos of a player's own copy (docs/features/collections/home-collection/README.md). Every lookup
 * a page could reach is bound to the owner - somebody else's photo is "not found".
 */
readonly final class CopyPhotoRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws CopyPhotoNotFound
     */
    public function get(string $copyPhotoId): CopyPhoto
    {
        if (!Uuid::isValid($copyPhotoId)) {
            throw new CopyPhotoNotFound();
        }

        return $this->entityManager->find(CopyPhoto::class, $copyPhotoId) ?? throw new CopyPhotoNotFound();
    }

    /**
     * @throws CopyPhotoNotFound
     */
    public function getOwnedBy(string $copyPhotoId, Player $player): CopyPhoto
    {
        $photo = $this->get($copyPhotoId);

        if ($photo->player->id->equals($player->id) === false) {
            throw new CopyPhotoNotFound();
        }

        return $photo;
    }

    /**
     * A photo of the given collection item of the given player - anything else (another item's photo, somebody
     * else's, a photo of "Previously owned") is "not found".
     *
     * @throws CopyPhotoNotFound
     */
    public function getOnItemOf(string $copyPhotoId, string $collectionItemId, string $playerId): CopyPhoto
    {
        $photo = $this->get($copyPhotoId);

        if (
            strtolower($photo->player->id->toString()) !== strtolower($playerId)
            || $photo->collectionItem === null
            || strtolower($photo->collectionItem->id->toString()) !== strtolower($collectionItemId)
        ) {
            throw new CopyPhotoNotFound();
        }

        return $photo;
    }

    /**
     * The photos of the given items in one statement, in their order (position, then id) - every item of one player
     * or of several, as the caller needs (the items are the caller's own: this reads nothing else).
     *
     * @param list<CollectionItem> $items
     * @return list<CopyPhoto>
     */
    public function ofCollectionItems(array $items): array
    {
        if ($items === []) {
            return [];
        }

        /** @var list<CopyPhoto> $photos */
        $photos = $this->entityManager->createQueryBuilder()
            ->select('photo')
            ->from(CopyPhoto::class, 'photo')
            ->where('AMONG_UUIDS(IDENTITY(photo.collectionItem), :items) = true')
            ->setParameter('items', AmongUuidsFunction::listOf(array_unique(array_map(
                static fn (CollectionItem $item): string => $item->id->toString(),
                $items,
            ))))
            ->orderBy('photo.position', 'ASC')
            ->addOrderBy('photo.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $photos;
    }

    /**
     * The photos on every item of one collection - its holder's (organization-collections.md: a hand-over deletes them).
     *
     * @return list<CopyPhoto>
     */
    public function ofCollection(Collection $collection): array
    {
        /** @var list<CopyPhoto> $photos */
        $photos = $this->entityManager->createQueryBuilder()
            ->select('photo')
            ->from(CopyPhoto::class, 'photo')
            ->join('photo.collectionItem', 'item')
            ->where('item.collection = :collection')
            ->setParameter('collection', $collection->id->toString())
            ->getQuery()
            ->getResult();

        return $photos;
    }

    /**
     * @return list<CopyPhoto>
     */
    public function ofPreviouslyOwnedPuzzle(PreviouslyOwnedPuzzle $entry): array
    {
        /** @var list<CopyPhoto> $photos */
        $photos = $this->entityManager->createQueryBuilder()
            ->select('photo')
            ->from(CopyPhoto::class, 'photo')
            ->where('photo.previouslyOwnedPuzzle = :entry')
            ->setParameter('entry', $entry->id->toString())
            ->orderBy('photo.position', 'ASC')
            ->addOrderBy('photo.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $photos;
    }

    /**
     * The ids of the player's rows on the given objects - a copied item has its own row on the same object, so "this
     * photo is on the listing" is a question about the object, not about one row (ListingPhotoPicker). By the
     * player's index; never for display.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function idsOnObjectsOf(string $playerId, array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        /** @var list<array{id: \Ramsey\Uuid\UuidInterface}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('photo.id')
            ->from(CopyPhoto::class, 'photo')
            ->where('photo.player = :player')
            ->andWhere('photo.path IN (:paths)')
            ->setParameter('player', $playerId)
            ->setParameter('paths', $paths, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row): string => $row['id']->toString(), $rows);
    }

    public function save(CopyPhoto $copyPhoto): void
    {
        $this->entityManager->persist($copyPhoto);
    }

    public function delete(CopyPhoto $copyPhoto): void
    {
        $this->entityManager->remove($copyPhoto);
    }
}
