<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PreviouslyOwned;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Entity\PreviouslyOwnedPuzzle;
use SpeedPuzzling\Web\Entity\SoldSwappedItem;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Repository\PreviouslyOwnedPuzzleRepository;
use SpeedPuzzling\Web\Repository\WishListItemRepository;
use SpeedPuzzling\Web\Results\PreviouslyOwned\SaleAtHome;
use SpeedPuzzling\Web\Value\CustomValues;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;

/**
 * The one place that decides what a sale does to the seller's collections (docs/features/collections/home-collection/
 * README.md "Selling and swapping", D4 + D5). Called by MarkPuzzleAsSoldOrSwappedHandler::removeEverywhere() - for one
 * listing from the sold dialog and for each listing of the bulk action - AFTER the sale is recorded.
 *
 * Only the items that count as owned (OwnedCollectionItem): the puzzle stays on the player's other lists, untouched.
 * How many copies the player owns = the largest `copies` over those items of the puzzle:
 *
 * - more than one: every item holding that largest number keeps the puzzle with one copy less (items below it are not
 *   touched); a "Previously owned" entry records the copy that left - a copy of the comment and the values of the item
 *   it came from (the main collection's item first, then the oldest), no photos (they stay with the copies at home);
 * - exactly one, "Also remove it from my collection" on (the default): every item goes and so does the wishlist entry
 *   (as before S5); ONE entry keeps the items' comment and values joined (main collection's item first, then the
 *   oldest - an earlier item's value wins), every photo (re-pointed, never copied - one row per stored object, BEFORE the
 *   items are deleted: their foreign key would cascade the photos away), the names of the collections and the oldest
 *   added date;
 * - exactly one, switch off: nothing changes at home; the sale is recorded and nothing more;
 * - none: the wishlist entry goes as before, no entry (nothing at home to remember).
 *
 * Writes through repositories only, nothing is flushed - the handler's transaction writes it all or nothing.
 */
readonly final class SoldCopyLeavesHome
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private CopyPhotoRepository $copyPhotoRepository,
        private PreviouslyOwnedPuzzleRepository $previouslyOwnedPuzzleRepository,
        private WishListItemRepository $wishListItemRepository,
    ) {
    }

    public function afterSale(SoldSwappedItem $sale, HowPuzzleLeft $how, bool $keepInCollection = false): SaleAtHome
    {
        $player = $sale->seller;

        if ($player === null) {
            return new SaleAtHome(SaleAtHome::NOT_OWNED);
        }

        $items = self::inOrder($this->collectionItemRepository->findOwnedByPlayerAndPuzzle(
            $player->id->toString(),
            $sale->puzzle->id->toString(),
        ));

        if ($items === []) {
            $this->removeFromWishList($sale);

            return new SaleAtHome(SaleAtHome::NOT_OWNED);
        }

        $owned = max(array_map(static fn (CollectionItem $item): int => $item->copies, $items));

        if ($owned > 1) {
            return $this->oneCopyLess($sale, $how, $items, $owned);
        }

        if ($keepInCollection) {
            return new SaleAtHome(SaleAtHome::KEPT, 1, self::copiesOf($items));
        }

        $this->lastCopyLeaves($sale, $how, $items);

        return new SaleAtHome(SaleAtHome::REMOVED);
    }

    /**
     * @param non-empty-list<CollectionItem> $items in order
     */
    private function oneCopyLess(SoldSwappedItem $sale, HowPuzzleLeft $how, array $items, int $owned): SaleAtHome
    {
        $holdingMost = array_values(array_filter($items, static fn (CollectionItem $item): bool => $item->copies === $owned));
        // The largest number is held by one item at least
        assert($holdingMost !== [] && $sale->seller !== null);
        $source = $holdingMost[0];

        $entry = new PreviouslyOwnedPuzzle(
            id: Uuid::uuid7(),
            player: $sale->seller,
            puzzle: $sale->puzzle,
            soldSwappedItem: $sale,
            copies: 1,
            comment: $source->comment,
            collectionNames: self::collectionNamesOf($holdingMost),
            ownedSince: self::oldestAddedAt($holdingMost),
            leftAt: $sale->soldAt,
            how: $how,
        );
        $entry->changeCustomValues($source->customValues());
        $this->previouslyOwnedPuzzleRepository->save($entry);

        foreach ($holdingMost as $item) {
            // From 2..99 one less - never below one, never refused
            $item->changeCopies($item->copies - 1);
        }

        return new SaleAtHome(SaleAtHome::ONE_COPY_LESS, $owned - 1, self::copiesOf($items));
    }

    /**
     * @param non-empty-list<CollectionItem> $items in order
     */
    private function lastCopyLeaves(SoldSwappedItem $sale, HowPuzzleLeft $how, array $items): void
    {
        assert($sale->seller !== null);
        $values = new CustomValues();
        $comment = null;

        foreach ($items as $item) {
            // What an earlier item holds wins; a later one fills only the gaps
            $values = $item->customValues()->with($values->values);
            $comment ??= ($item->comment !== null && trim($item->comment) !== '' ? $item->comment : null);
        }

        $entry = new PreviouslyOwnedPuzzle(
            id: Uuid::uuid7(),
            player: $sale->seller,
            puzzle: $sale->puzzle,
            soldSwappedItem: $sale,
            copies: 1,
            comment: $comment,
            collectionNames: self::collectionNamesOf($items),
            ownedSince: self::oldestAddedAt($items),
            leftAt: $sale->soldAt,
            how: $how,
        );
        $entry->changeCustomValues($values);
        // Persisted before any photo points at it (the insert comes first in the flush)
        $this->previouslyOwnedPuzzleRepository->save($entry);

        // Every photo moves to the entry - BEFORE the items are deleted. A copied item has its own rows on the same
        // objects: one row per object moves, the other rows go with their item.
        $order = [];
        foreach ($items as $index => $item) {
            $order[spl_object_id($item)] = $index;
        }

        $photos = $this->copyPhotoRepository->ofCollectionItems($items);
        usort($photos, static fn (CopyPhoto $a, CopyPhoto $b): int => [
            $a->collectionItem !== null ? ($order[spl_object_id($a->collectionItem)] ?? PHP_INT_MAX) : PHP_INT_MAX,
            $a->position,
            $a->id->toString(),
        ] <=> [
            $b->collectionItem !== null ? ($order[spl_object_id($b->collectionItem)] ?? PHP_INT_MAX) : PHP_INT_MAX,
            $b->position,
            $b->id->toString(),
        ]);

        $moved = [];
        $position = 0;

        foreach ($photos as $photo) {
            if (isset($moved[$photo->path])) {
                continue;
            }

            $photo->moveToPreviouslyOwned($entry, $position);
            $moved[$photo->path] = true;
            $position++;
        }

        foreach ($items as $item) {
            $this->collectionItemRepository->delete($item);
        }

        $this->removeFromWishList($sale);
    }

    private function removeFromWishList(SoldSwappedItem $sale): void
    {
        if ($sale->seller === null) {
            return;
        }

        $wishListItem = $this->wishListItemRepository->findByPlayerAndPuzzle($sale->seller, $sale->puzzle);

        if ($wishListItem !== null) {
            $this->wishListItemRepository->delete($wishListItem);
        }
    }

    /**
     * The main collection's item first, then the oldest (ties: the id) - the order values, comment and photos are
     * joined in.
     *
     * @param array<CollectionItem> $items
     * @return list<CollectionItem>
     */
    private static function inOrder(array $items): array
    {
        $items = array_values($items);

        usort($items, static fn (CollectionItem $a, CollectionItem $b): int => [
            $a->collection === null ? 0 : 1,
            $a->addedAt,
            $a->id->toString(),
        ] <=> [
            $b->collection === null ? 0 : 1,
            $b->addedAt,
            $b->id->toString(),
        ]);

        return $items;
    }

    /**
     * The names as they are now - a snapshot; the main collection is kept as Collection::SYSTEM_ID and worded in the
     * reader's language when shown.
     *
     * @param list<CollectionItem> $items
     * @return list<string>
     */
    private static function collectionNamesOf(array $items): array
    {
        $names = [];

        foreach ($items as $item) {
            $names[] = $item->collection === null ? Collection::SYSTEM_ID : $item->collection->name;
        }

        return array_values(array_unique($names));
    }

    /**
     * @param non-empty-list<CollectionItem> $items
     */
    private static function oldestAddedAt(array $items): \DateTimeImmutable
    {
        return min(array_map(static fn (CollectionItem $item): \DateTimeImmutable => $item->addedAt, $items));
    }

    /**
     * @param list<CollectionItem> $items
     * @return array<string, int>
     */
    private static function copiesOf(array $items): array
    {
        $copies = [];

        foreach ($items as $item) {
            $copies[strtolower($item->id->toString())] = $item->copies;
        }

        return $copies;
    }
}
