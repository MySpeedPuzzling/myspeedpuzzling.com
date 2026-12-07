<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Set a field…" on the puzzles selected on one of the owner's collection pages (docs/features/collections/bulk-actions.md,
 * docs/features/collections/home-collection/README.md "Owner tools"): one of the owner's own fields for collection
 * items, one value as it was typed (CustomValues::normalise() reads it - never empty), on the items of the selected
 * puzzles in that collection. `onlyWhereEmpty` leaves an item that holds a value for the field as it is.
 *
 * The value is private: GenericObjectSerializer never prints it.
 */
readonly final class SetCollectionItemsCustomValue
{
    /**
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public string $playerId,
        // The collection the page shows, null = the system collection
        public null|string $collectionId,
        public array $puzzleIds,
        public string $fieldId,
        public string $value,
        public bool $onlyWhereEmpty,
    ) {
    }
}
