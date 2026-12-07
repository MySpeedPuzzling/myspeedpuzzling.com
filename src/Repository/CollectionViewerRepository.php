<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CollectionViewerNotFound;

/**
 * Write side of the players a collection is shared with ("Only people I choose", docs/features/collections/
 * home-collection/README.md "Sharing with chosen people"). `null` collection = the owner's main collection.
 */
readonly final class CollectionViewerRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws CollectionViewerNotFound
     */
    public function get(string $collectionViewerId): CollectionViewer
    {
        if (!Uuid::isValid($collectionViewerId)) {
            throw new CollectionViewerNotFound();
        }

        return $this->entityManager->find(CollectionViewer::class, $collectionViewerId)
            ?? throw new CollectionViewerNotFound();
    }

    public function findOne(Player $owner, null|Collection $collection, Player $viewer): null|CollectionViewer
    {
        return $this->entityManager->getRepository(CollectionViewer::class)->findOneBy([
            'owner' => $owner,
            'collection' => $collection,
            'viewer' => $viewer,
        ]);
    }

    public function countOf(Player $owner, null|Collection $collection): int
    {
        return $this->entityManager->getRepository(CollectionViewer::class)->count([
            'owner' => $owner,
            'collection' => $collection,
        ]);
    }

    public function save(CollectionViewer $collectionViewer): void
    {
        $this->entityManager->persist($collectionViewer);
    }

    public function delete(CollectionViewer $collectionViewer): void
    {
        $this->entityManager->remove($collectionViewer);
    }
}
