<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Entity\ListingPhoto;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Exceptions\ListingPhotoNotFound;

/**
 * Write side of the public photos of a sell/swap listing (docs/features/collections/home-collection/README.md "On a
 * listing", D3).
 */
readonly final class ListingPhotoRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws ListingPhotoNotFound
     */
    public function get(string $listingPhotoId): ListingPhoto
    {
        if (!Uuid::isValid($listingPhotoId)) {
            throw new ListingPhotoNotFound();
        }

        return $this->entityManager->find(ListingPhoto::class, $listingPhotoId) ?? throw new ListingPhotoNotFound();
    }

    /**
     * @return list<ListingPhoto>
     */
    public function ofListing(SellSwapListItem $listing): array
    {
        /** @var list<ListingPhoto> $photos */
        $photos = $this->entityManager->createQueryBuilder()
            ->select('photo')
            ->from(ListingPhoto::class, 'photo')
            ->where('photo.listing = :listing')
            ->setParameter('listing', $listing->id->toString())
            ->orderBy('photo.position', 'ASC')
            ->addOrderBy('photo.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $photos;
    }

    /**
     * The photos of several listings in one statement, in their order (listing, position, id)
     *
     * @param array<SellSwapListItem> $listings
     * @return list<ListingPhoto>
     */
    public function ofListings(array $listings): array
    {
        if ($listings === []) {
            return [];
        }

        /** @var list<ListingPhoto> $photos */
        $photos = $this->entityManager->createQueryBuilder()
            ->select('photo')
            ->from(ListingPhoto::class, 'photo')
            ->where('AMONG_UUIDS(IDENTITY(photo.listing), :listings) = true')
            ->setParameter('listings', AmongUuidsFunction::listOf(array_map(
                static fn (SellSwapListItem $listing): string => $listing->id->toString(),
                $listings,
            )))
            ->orderBy('photo.listing', 'ASC')
            ->addOrderBy('photo.position', 'ASC')
            ->addOrderBy('photo.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $photos;
    }

    /**
     * The public copies made from these private photos, on any listing - they go with the photo
     *
     * @param array<CopyPhoto> $copyPhotos
     * @return list<ListingPhoto>
     */
    public function madeFrom(array $copyPhotos): array
    {
        if ($copyPhotos === []) {
            return [];
        }

        /** @var list<ListingPhoto> $photos */
        $photos = $this->entityManager->createQueryBuilder()
            ->select('photo')
            ->from(ListingPhoto::class, 'photo')
            ->where('photo.copyPhoto IN (:copyPhotos)')
            ->setParameter('copyPhotos', array_values(array_unique(array_map(
                static fn (CopyPhoto $copyPhoto): string => $copyPhoto->id->toString(),
                $copyPhotos,
            ))), ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return $photos;
    }

    public function save(ListingPhoto $listingPhoto): void
    {
        $this->entityManager->persist($listingPhoto);
    }

    public function delete(ListingPhoto $listingPhoto): void
    {
        $this->entityManager->remove($listingPhoto);
    }
}
