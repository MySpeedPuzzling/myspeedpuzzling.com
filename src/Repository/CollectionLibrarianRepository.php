<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionLibrarian;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\Player;

readonly final class CollectionLibrarianRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findOne(Collection $collection, Player $player): null|CollectionLibrarian
    {
        return $this->entityManager->getRepository(CollectionLibrarian::class)->findOneBy([
            'collection' => $collection,
            'player' => $player,
        ]);
    }

    /**
     * An entry of another collection is none of this one's
     */
    public function findInCollection(Collection $collection, string $collectionLibrarianId): null|CollectionLibrarian
    {
        if (Uuid::isValid($collectionLibrarianId) === false) {
            return null;
        }

        return $this->entityManager->getRepository(CollectionLibrarian::class)->findOneBy([
            'id' => $collectionLibrarianId,
            'collection' => $collection,
        ]);
    }

    /**
     * @return list<CollectionLibrarian>
     */
    public function findByCollection(Collection $collection): array
    {
        return $this->entityManager->getRepository(CollectionLibrarian::class)->findBy(['collection' => $collection]);
    }

    /**
     * @return list<CollectionLibrarian> of every collection of the organization
     */
    public function findByOrganization(Organization $organization): array
    {
        /** @var list<CollectionLibrarian> $librarians */
        $librarians = $this->entityManager->createQueryBuilder()
            ->select('librarian')
            ->from(CollectionLibrarian::class, 'librarian')
            ->join('librarian.collection', 'collection')
            ->where('collection.organization = :organization')
            ->setParameter('organization', $organization->id->toString())
            ->getQuery()
            ->getResult();

        return $librarians;
    }

    public function save(CollectionLibrarian $librarian): void
    {
        $this->entityManager->persist($librarian);
    }

    public function delete(CollectionLibrarian $librarian): void
    {
        $this->entityManager->remove($librarian);
    }
}
