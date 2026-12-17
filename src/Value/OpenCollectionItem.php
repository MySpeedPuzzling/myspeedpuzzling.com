<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * The one rule "this collection item is still on its list" (docs/features/collections/types-and-look.md "Done (To do,
 * Ordered)"): it was not finished, or its collection keeps no Done section (CollectionType::keepsDone() - a finished item
 * of a list that became "My puzzles" is simply in it).
 *
 * Every page, count and API answer that lists a collection shows its open items only - the finished ones tell what the
 * owner solved or got, and that is for the owner's own "Done" section alone (GetDoneCollectionItems). A count follows the
 * same rule, or it would give the finished ones away.
 *
 * condition() and joinedCondition() for SQL, is() for PHP - OpenCollectionItemTest keeps them equal for every type.
 */
final class OpenCollectionItem
{
    /**
     * WHERE / SELECT fragment: the collection_item row of `$alias` is open. Safe behind NOT or next to OR. The
     * collection is looked up only for a finished item.
     */
    public static function condition(string $alias): string
    {
        $keepingDone = self::typesKeepingDone();

        return "({$alias}.done_at IS NULL OR NOT EXISTS (SELECT 1 FROM collection done_list WHERE done_list.id = {$alias}.collection_id AND done_list.type IN ({$keepingDone})))";
    }

    /**
     * The same for a statement that has the item's collection joined (no row = the main collection).
     */
    public static function joinedCondition(string $alias, string $collectionAlias): string
    {
        $keepingDone = self::typesKeepingDone();

        return "({$alias}.done_at IS NULL OR {$collectionAlias}.id IS NULL OR {$collectionAlias}.type NOT IN ({$keepingDone}))";
    }

    /**
     * The same in PHP: an item in a collection of this type, null = the main collection.
     */
    public static function is(null|DateTimeImmutable $doneAt, null|CollectionType $type): bool
    {
        return $doneAt === null || $type === null || $type->keepsDone() === false;
    }

    private static function typesKeepingDone(): string
    {
        return implode(', ', array_map(
            static fn (CollectionType $type): string => "'{$type->value}'",
            array_filter(CollectionType::cases(), static fn (CollectionType $type): bool => $type->keepsDone()),
        ));
    }
}
