<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Gallery;
use SpeedPuzzling\Web\Entity\GalleryViewer;
use SpeedPuzzling\Web\Entity\Player;

/**
 * Write side of the people a gallery is shared with (docs/features/galleries.md §2.2) - the CollectionViewerRepository
 * pattern.
 */
readonly final class GalleryViewerRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findOne(Gallery $gallery, Player $viewer): null|GalleryViewer
    {
        return $this->entityManager->getRepository(GalleryViewer::class)->findOneBy([
            'gallery' => $gallery,
            'viewer' => $viewer,
        ]);
    }

    public function countOf(Gallery $gallery): int
    {
        return $this->entityManager->getRepository(GalleryViewer::class)->count([
            'gallery' => $gallery,
        ]);
    }

    public function save(GalleryViewer $galleryViewer): void
    {
        $this->entityManager->persist($galleryViewer);
    }

    public function delete(GalleryViewer $galleryViewer): void
    {
        $this->entityManager->remove($galleryViewer);
    }
}
