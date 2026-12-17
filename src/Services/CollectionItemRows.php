<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;

/**
 * The one place that decides what happens to what a collection item holds - the owner's own values, the number of
 * copies and the photos of the copy - when an item is copied or when two items of one player become one
 * (docs/features/collections/home-collection/README.md "One player, one puzzle, one collection", "Photos of your copy";
 * docs/features/custom-fields.md "Copy, move, merge, remove"). A move keeps the row and needs nothing here.
 *
 * Callers: CopyPuzzlesToCollectionHandler (copy), MovePuzzlesToCollectionHandler / MovePuzzleToCollectionHandler (move
 * into a collection that already holds the puzzle) and ApprovePuzzleMergeRequestHandler (the player had both puzzles in
 * one collection). Nothing is read out or shown; nothing is flushed - the caller's transaction writes it.
 */
readonly final class CollectionItemRows
{
    public function __construct(
        private CopyPhotoRepository $copyPhotoRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Each copy starts with its source's values, its number of copies and its photos - new rows on the same stored
     * objects (an object goes only when no row references it). One statement for any number of pairs.
     *
     * @param list<array{CollectionItem, CollectionItem}> $pairs [source, copy] - the copy is new, of the same player
     */
    public function copy(array $pairs): void
    {
        if ($pairs === []) {
            return;
        }

        $copyOf = [];

        foreach ($pairs as [$source, $copy]) {
            $copy->changeCustomValues($source->customValues());
            // The source's number is 1 to MAX_COPIES already - this never refuses
            $copy->changeCopies($source->copies);
            $copyOf[spl_object_id($source)] = $copy;
        }

        $sources = array_map(static fn (array $pair): CollectionItem => $pair[0], $pairs);

        foreach ($this->copyPhotoRepository->ofCollectionItems($sources) as $photo) {
            $copy = $photo->collectionItem !== null ? ($copyOf[spl_object_id($photo->collectionItem)] ?? null) : null;

            if ($copy !== null) {
                $this->copyPhotoRepository->save($photo->copyFor($copy, Uuid::uuid7()));
            }
        }
    }

    /**
     * Two items of one player become one; call it BEFORE the leaving item is deleted. The staying item keeps what it
     * holds: its values' gaps are filled from the leaving item, it keeps the larger number of copies (never the sum),
     * and the leaving item's photos move to it after its own - every one of them, no MAX_PER_ITEM cap (a moderator's
     * merge never deletes a player's photo; the cap is for adding). The photos are re-pointed rows: the leaving item's
     * foreign key would cascade them away otherwise.
     *
     * Pairs are taken in order (a puzzle merge of several puzzles: the first merged item fills the gaps first). One
     * statement for any number of pairs.
     *
     * @param list<array{CollectionItem, CollectionItem}> $pairs [staying, leaving] - of one player each
     */
    public function becomeOne(array $pairs): void
    {
        if ($pairs === []) {
            return;
        }

        $items = [];

        foreach ($pairs as [$staying, $leaving]) {
            $items[] = $staying;
            $items[] = $leaving;
        }

        $photos = $this->photosOf($items);

        foreach ($pairs as [$staying, $leaving]) {
            $staying->fillCustomValueGapsFrom($leaving);
            $staying->keepTheLargerCopiesOf($leaving);

            // Two merged puzzles on one list: finished on either = finished. A puzzle moved onto a list that has it
            // finished is wanted there once more - the move handlers open it
            if ($staying->collection === $leaving->collection) {
                $staying->takeDoneFrom($leaving);
                $staying->keepWhoAddedBoth($leaving);
            }

            $next = 0;

            foreach ($photos as $photo) {
                if ($photo->collectionItem === $staying) {
                    $next = max($next, $photo->position + 1);
                }
            }

            foreach ($photos as $photo) {
                if ($photo->collectionItem === $leaving) {
                    $photo->moveToItem($staying, $next);
                    $next++;
                }
            }
        }
    }

    /**
     * The items' photos as the database holds them, plus the ones already moved onto one of them in this unit of work
     * and not written yet (a merge of several puzzles meets the same staying item twice) - in their order.
     *
     * @param list<CollectionItem> $items
     * @return list<CopyPhoto>
     */
    private function photosOf(array $items): array
    {
        $photos = [];

        foreach ($this->copyPhotoRepository->ofCollectionItems($items) as $photo) {
            $photos[spl_object_id($photo)] = $photo;
        }

        $itemIds = array_map(spl_object_id(...), $items);

        foreach ($this->entityManager->getUnitOfWork()->getIdentityMap()[CopyPhoto::class] ?? [] as $managed) {
            if ($managed instanceof CopyPhoto && $managed->collectionItem !== null && in_array(spl_object_id($managed->collectionItem), $itemIds, true)) {
                $photos[spl_object_id($managed)] = $managed;
            }
        }

        $photos = array_values($photos);
        usort($photos, static fn (CopyPhoto $a, CopyPhoto $b): int => [$a->position, $a->id->toString()] <=> [$b->position, $b->id->toString()]);

        return $photos;
    }
}
