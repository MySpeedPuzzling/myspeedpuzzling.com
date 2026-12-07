<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Gallery;
use SpeedPuzzling\Web\Entity\GalleryItem;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;

/**
 * Write side of the finishes in albums (docs/features/galleries.md §2.3). Removing an item never touches its result.
 */
readonly final class GalleryItemRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findOne(Gallery $gallery, PuzzleSolvingTime $result): null|GalleryItem
    {
        return $this->entityManager->getRepository(GalleryItem::class)->findOneBy([
            'gallery' => $gallery,
            'puzzleSolvingTime' => $result,
        ]);
    }

    /**
     * Every item, in any gallery, of these results
     *
     * @param list<PuzzleSolvingTime> $results
     * @return list<GalleryItem>
     */
    public function ofResults(array $results): array
    {
        if ($results === []) {
            return [];
        }

        /** @var list<GalleryItem> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item')
            ->from(GalleryItem::class, 'item')
            ->where('item.puzzleSolvingTime IN (:results)')
            ->setParameter('results', $results)
            ->getQuery()
            ->getResult();

        return $items;
    }

    /**
     * @return list<GalleryItem> in their order
     */
    public function ofGallery(Gallery $gallery): array
    {
        return $this->entityManager->getRepository(GalleryItem::class)->findBy(
            ['gallery' => $gallery],
            ['sort' => 'ASC', 'addedAt' => 'ASC'],
        );
    }

    public function save(GalleryItem $item): void
    {
        $this->entityManager->persist($item);
    }

    public function delete(GalleryItem $item): void
    {
        $this->entityManager->remove($item);
    }
}
