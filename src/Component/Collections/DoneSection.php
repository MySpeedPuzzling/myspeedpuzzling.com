<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component\Collections;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetDoneCollectionItems;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\DoneCollectionItem;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The finished puzzles of a list that finishes them, under the list (docs/features/collections/types-and-look.md "Done
 * (To do, Ordered, Wishlist)"). It tells what the owner solved or got, so it asks here, in one place, who is looking: anybody but the
 * signed-in owner gets nothing at all, whatever page or stream includes it. A list without a Done section renders nothing
 * either.
 */
#[AsTwigComponent]
final class DoneSection
{
    // Null = the main collection, which keeps no Done section
    public null|string $collectionId = null;

    // Unfolded - after one of its own rows changed
    public bool $unfolded = false;

    // The puzzles still on the list, when the page knows them already
    public null|int $openCount = null;

    private null|Collection $list = null;

    /** @var null|list<DoneCollectionItem> */
    private null|array $items = null;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionRepository $collectionRepository,
        readonly private GetDoneCollectionItems $getDoneCollectionItems,
        readonly private GetCollectionItems $getCollectionItems,
    ) {
    }

    public function isShown(): bool
    {
        return $this->getList() !== null;
    }

    public function getList(): null|Collection
    {
        if ($this->list !== null) {
            return $this->list;
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($this->collectionId === null || $viewer === null) {
            return null;
        }

        try {
            $collection = $this->collectionRepository->get($this->collectionId);
        } catch (CollectionNotFound) {
            return null;
        }

        if ($collection->player->id->toString() !== $viewer->playerId || $collection->type->keepsDone() === false) {
            return null;
        }

        return $this->list = $collection;
    }

    /**
     * @return list<DoneCollectionItem>
     */
    public function getItems(): array
    {
        $list = $this->getList();

        if ($list === null) {
            return [];
        }

        return $this->items ??= $this->getDoneCollectionItems->ofSignedInOwner($list->id->toString(), $list->player->id->toString());
    }

    public function getDoneCount(): int
    {
        return count($this->getItems());
    }

    public function getAllCount(): int
    {
        $list = $this->getList();

        if ($list === null) {
            return 0;
        }

        $this->openCount ??= $this->getCollectionItems->countByCollectionAndPlayer($list->id->toString(), $list->player->id->toString());

        return $this->getDoneCount() + $this->openCount;
    }
}
