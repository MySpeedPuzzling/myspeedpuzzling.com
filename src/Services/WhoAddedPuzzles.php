<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetWhoAddedPuzzles;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\WhoAddedPuzzle;
use SpeedPuzzling\Web\Value\CollectionVisibility;

/**
 * "Added by …" of a list as the current viewer may know it - for the collection's page and API v1. Costs nothing unless
 * somebody but the owner added a puzzle of it.
 */
readonly final class WhoAddedPuzzles
{
    public function __construct(
        private CollectionAccess $collectionAccess,
        private GetWhoAddedPuzzles $getWhoAddedPuzzles,
        private GetCollectionItems $getCollectionItems,
    ) {
    }

    /**
     * @param array<CollectionItemOverview> $items
     * @return array<string, WhoAddedPuzzle> keyed by the item's id
     */
    public function on(array $items, string $ownerId, null|string $collectionId, CollectionVisibility $visibility, null|string $organizationId): array
    {
        return array_any($items, static fn (CollectionItemOverview $item): bool => $item->addedBySomeoneElse)
            ? $this->inCollection($ownerId, $collectionId, $visibility, $organizationId)
            : [];
    }

    /**
     * Of one puzzle of a collection, for an answer that changes its row
     */
    public function ofPuzzle(Collection $collection, string $puzzleId): null|WhoAddedPuzzle
    {
        $ownerId = $collection->player->id->toString();
        $collectionId = $collection->id->toString();
        $item = $this->getCollectionItems->getByPuzzleIdAndPlayerId($puzzleId, $ownerId, $collectionId);

        return $item === null
            ? null
            : $this->on([$item], $ownerId, $collectionId, $collection->visibility, $collection->organization?->id->toString())[$item->collectionItemId] ?? null;
    }

    /**
     * @return array<string, WhoAddedPuzzle> keyed by the item's id
     */
    public function inCollection(string $ownerId, null|string $collectionId, CollectionVisibility $visibility, null|string $organizationId): array
    {
        if (
            $collectionId === null
            || $this->collectionAccess->seesWhoAdded($ownerId, $collectionId, $visibility, $organizationId) === false
        ) {
            return [];
        }

        return $this->getWhoAddedPuzzles->inCollection($collectionId, $this->collectionAccess->viewerId());
    }
}
