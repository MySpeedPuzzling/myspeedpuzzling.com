<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\CollectionItem;

/**
 * The one rule "nothing is lost when this item goes": it holds no comment, one copy, no value of the player's own fields and
 * no photo of the copy, and nobody else put it there. Only such an item may leave a collection at one tap
 * (docs/features/puzzle-page.md "The four switches") - the photos and the values go with the row and no Undo could bring them
 * back. condition() in SQL draws the switch, is() in PHP decides when it is tapped; BareCollectionItemTest keeps them equal.
 */
final class BareCollectionItem
{
    /**
     * SELECT fragment: the collection_item row of `$alias` is bare. Says only whether the player's own fields have a value,
     * never which.
     */
    public static function condition(string $alias): string
    {
        return "(COALESCE({$alias}.comment, '') = '' AND {$alias}.copies = 1 AND {$alias}.custom_values IS NULL"
            . " AND {$alias}.added_by_someone_else = false AND {$alias}.done_at IS NULL AND {$alias}.earlier_done_at IS NULL"
            . " AND NOT EXISTS (SELECT 1 FROM copy_photo photo_of_copy WHERE photo_of_copy.collection_item_id = {$alias}.id))";
    }

    public static function is(CollectionItem $item, bool $hasPhotos): bool
    {
        return ($item->comment ?? '') === ''
            && $item->copies === 1
            && $item->customValues()->isEmpty()
            && $item->addedBySomeoneElse === false
            && $item->doneAt === null
            && $item->earlierDoneAt === null
            && $hasPhotos === false;
    }

    /**
     * May the puzzle leave the player's collection at one tap? Only when it is in one of their collections and on no other
     * list, with nothing written on it, and is neither for sale nor lent. Finished items of a list (OpenCollectionItem)
     * are not on it any more and do not count.
     */
    public static function goesAtOnce(int $openItems, bool $isOwned, bool $isBare, bool $isForSale, bool $isLent): bool
    {
        return $openItems === 1 && $isOwned && self::leavesItsLineAtOnce($isOwned, false, $isBare, $isForSale, $isLent);
    }

    /**
     * The same for a line that names its collection ("Remove from X" in a ⋯ list): the puzzle may be on other lists too, and
     * a list of puzzles the player does not (necessarily) have knows nothing of offers and loans. A club's collection always
     * asks: others look after it too.
     */
    public static function leavesItsLineAtOnce(bool $isOwned, bool $ofOrganization, bool $isBare, bool $isForSale, bool $isLent): bool
    {
        return $isBare && $ofOrganization === false && ($isOwned === false || ($isForSale === false && $isLent === false));
    }
}
