<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\TooManyPuzzlesSelected;
use SpeedPuzzling\Web\Results\CollectionOverview;
use Symfony\Component\HttpFoundation\Request;

/**
 * The puzzles a player selected on one of their collection pages (docs/features/collections/bulk-actions.md) - read
 * from the POST body, never the URL (PuzzleSelection).
 */
readonly final class CollectionSelection
{
    public const string CSRF_TOKEN_ID = PuzzleSelection::CSRF_TOKEN_ID;

    /**
     * @param list<string> $puzzleIds
     */
    private function __construct(
        public array $puzzleIds,
        // The collection the page shows, null = the system collection
        public null|string $collectionId,
        public string $collectionName,
        // Null = the system collection
        public null|CollectionType $type,
        // The organization the collection belongs to (organization-collections.md)
        public null|string $organizationId = null,
    ) {
    }

    /**
     * Null when the page's collection is not one of the player's own.
     *
     * @param array<CollectionOverview> $playerCollections
     *
     * @throws TooManyPuzzlesSelected
     */
    public static function fromRequest(
        Request $request,
        string $collectionId,
        array $playerCollections,
        string $systemCollectionName,
        int $max = PuzzleSelection::MAX_PUZZLES,
    ): null|self {
        $puzzleIds = PuzzleSelection::fromRequest($request, $max)->puzzleIds;

        if ($collectionId === Collection::SYSTEM_ID) {
            return new self($puzzleIds, null, $systemCollectionName, null);
        }

        foreach ($playerCollections as $collection) {
            if ($collection->collectionId === $collectionId) {
                return new self($puzzleIds, $collectionId, $collection->name, $collection->type, $collection->organizationId);
            }
        }

        return null;
    }

    /**
     * Does the page list the player's own puzzles (OwnedCollectionItem)? Only those can be lent or get shelf labels.
     */
    public function countsAsOwned(): bool
    {
        return OwnedCollectionItem::in($this->type, $this->organizationId !== null);
    }

    public function routeCollectionId(): string
    {
        return $this->collectionId ?? Collection::SYSTEM_ID;
    }
}
