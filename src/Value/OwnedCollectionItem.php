<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The one rule "this collection item is a puzzle the player owns" (docs/features/collections/types-and-look.md
 * "Owned - one rule"): it is in the main collection (no collection row) or in a collection whose type counts as owned
 * (CollectionType::countsAsOwned()) and that belongs to no organization. An item of any other collection - ordered,
 * sold, a plain list… - is on a list of the player's and says nothing about what they have at home; an item of an
 * organization's collection is the club's puzzle that the player only holds the row of
 * (docs/features/collections/organization-collections.md, O2).
 *
 * condition() and joinedCondition() for SQL, in() for PHP - OwnedCollectionItemTest keeps them equal for every type. Every file that reads
 * or writes collection_item uses the rule or is classified in CollectionItemReadersAreClassifiedTest.
 */
final class OwnedCollectionItem
{
    /**
     * WHERE / SELECT fragment: the collection_item row of `$alias` counts as owned. Safe behind NOT or next to OR.
     *
     * Written as "not in a collection of another type", not as "main collection OR an owned one": the planner turns it
     * into an anti join and estimates it right, while an OR over a subquery is run per row and counted as half the rows.
     * Both say the same - the foreign key makes sure a collection_id has its collection. For a WHERE; as a value (in a
     * SELECT, an aggregate) join the collection and take joinedCondition().
     */
    public static function condition(string $alias): string
    {
        $owned = self::ownedTypes();

        return "(NOT EXISTS (SELECT 1 FROM collection other_list WHERE other_list.id = {$alias}.collection_id AND (other_list.type NOT IN ({$owned}) OR other_list.organization_id IS NOT NULL)))";
    }

    /**
     * The same for a statement that has the item's collection joined: `$collectionAlias` is the row of
     * `LEFT JOIN collection … ON ….id = <item>.collection_id` (no row = the main collection).
     */
    public static function joinedCondition(string $collectionAlias): string
    {
        $owned = self::ownedTypes();

        return "({$collectionAlias}.id IS NULL OR ({$collectionAlias}.type IN ({$owned}) AND {$collectionAlias}.organization_id IS NULL))";
    }

    /**
     * The same in PHP: an item in a collection of this type, null = the main collection. `$ofOrganization`: the
     * collection belongs to an organization - asked on purpose by every caller, so none can forget it.
     */
    public static function in(null|CollectionType $type, bool $ofOrganization): bool
    {
        return $type === null || ($type->countsAsOwned() && $ofOrganization === false);
    }

    private static function ownedTypes(): string
    {
        return implode(', ', array_map(
            static fn (CollectionType $type): string => "'{$type->value}'",
            array_filter(CollectionType::cases(), static fn (CollectionType $type): bool => $type->countsAsOwned()),
        ));
    }
}
