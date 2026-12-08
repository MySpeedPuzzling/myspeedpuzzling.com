<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Gallery;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Value\GallerySource;

/**
 * Write side of player galleries (docs/features/galleries.md §2.2). Every owner route loads through getOwnedBy(): a
 * gallery of somebody else is the same GalleryNotFound as an unknown one.
 */
readonly final class GalleryRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws GalleryNotFound
     */
    public function get(string $galleryId): Gallery
    {
        if (Uuid::isValid($galleryId) === false) {
            throw new GalleryNotFound();
        }

        return $this->entityManager->find(Gallery::class, $galleryId) ?? throw new GalleryNotFound();
    }

    /**
     * @throws GalleryNotFound also for a gallery of somebody else
     */
    public function getOwnedBy(string $galleryId, string $ownerId): Gallery
    {
        $gallery = $this->get($galleryId);

        if (Uuid::isValid($ownerId) === false || $gallery->owner->id->equals(Uuid::fromString($ownerId)) === false) {
            throw new GalleryNotFound();
        }

        return $gallery;
    }

    /**
     * An album of this owner - the photo wall has its own messages (SharePhotoWall…), so it is no album's route's
     *
     * @throws GalleryNotFound also for somebody else's gallery and for the photo wall
     */
    public function getAlbumOwnedBy(string $galleryId, string $ownerId): Gallery
    {
        $gallery = $this->getOwnedBy($galleryId, $ownerId);

        if ($gallery->source !== GallerySource::Album) {
            throw new GalleryNotFound();
        }

        return $gallery;
    }

    public function photoWallOf(Player $owner): null|Gallery
    {
        return $this->entityManager->getRepository(Gallery::class)->findOneBy([
            'owner' => $owner,
            'source' => GallerySource::PhotoWall,
        ]);
    }

    /**
     * The albums a player has - what the free cap counts (the photo wall never does)
     */
    public function countAlbumsOf(Player $owner): int
    {
        return $this->entityManager->getRepository(Gallery::class)->count([
            'owner' => $owner,
            'source' => GallerySource::Album,
        ]);
    }

    /**
     * Galleries whose cover is one of these results
     *
     * @param list<PuzzleSolvingTime> $results
     * @return list<Gallery>
     */
    public function coveredByAnyOf(array $results): array
    {
        if ($results === []) {
            return [];
        }

        /** @var list<Gallery> $galleries */
        $galleries = $this->entityManager->createQueryBuilder()
            ->select('g')
            ->from(Gallery::class, 'g')
            ->where('g.coverSolvingTime IN (:results)')
            ->setParameter('results', $results)
            ->getQuery()
            ->getResult();

        return $galleries;
    }

    public function save(Gallery $gallery): void
    {
        $this->entityManager->persist($gallery);
    }

    /**
     * Its items and chosen people go with it (the foreign keys cascade); the photos are the results' and stay
     */
    public function delete(Gallery $gallery): void
    {
        $this->entityManager->remove($gallery);
    }
}
