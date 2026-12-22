<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Results\CollectionOverviewWithCount;
use SpeedPuzzling\Web\Results\CollectionPuzzleIds;
use SpeedPuzzling\Web\Results\Export\ExportableCollection;

/**
 * The one place that decides the order of a player's collections - the library, what visitors see there, every picker,
 * the API, the export (docs/features/collections/types-and-look.md "Library page"). CollectionOrderIsSaidOnceTest keeps it the only one.
 *
 * The player's own order is `collection.position`, for the main collection (which has no row)
 * `player.main_collection_position`; ReorderCollections writes them all at once. A collection without a position -
 * created since, or nothing was ever ordered - stands right under the main one, the newest first. So a player who never
 * ordered anything has the main collection first and the rest from the newest.
 */
final class CollectionOrder
{
    /** What the main collection is called in a list of ids to order */
    public const string MAIN = 'main';

    /**
     * ORDER BY of the custom collections: $collection = the collection's alias, $owner = the alias of its player
     */
    public static function sql(string $collection, string $owner): string
    {
        return "COALESCE({$collection}.position, {$owner}.main_collection_position, 0), {$collection}.created_at DESC, {$collection}.id DESC";
    }

    /**
     * Does this custom collection stand above the main one? Read with the row, so whoever has the collections can place
     * the main one without asking for anything more (withMain()).
     */
    public static function sqlBeforeMain(string $collection, string $owner): string
    {
        return "({$collection}.position IS NOT NULL AND {$collection}.position < COALESCE({$owner}.main_collection_position, 0))";
    }

    /**
     * The collections in their order with the main one at its place: `null` stands for it.
     *
     * @template T of CollectionOverview|CollectionOverviewWithCount|ExportableCollection|CollectionPuzzleIds
     * @param array<T> $collections as the queries returned them (sql())
     * @return list<null|T>
     */
    public static function withMain(array $collections): array
    {
        $above = array_filter($collections, static fn (CollectionOverview|CollectionOverviewWithCount|ExportableCollection|CollectionPuzzleIds $collection): bool => $collection->beforeMain);
        $below = array_filter($collections, static fn (CollectionOverview|CollectionOverviewWithCount|ExportableCollection|CollectionPuzzleIds $collection): bool => $collection->beforeMain === false);

        return [...array_values($above), null, ...array_values($below)];
    }
}
