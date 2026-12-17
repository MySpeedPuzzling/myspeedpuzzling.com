<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\NotPossibleOnThisList;
use SpeedPuzzling\Web\Repository\CollectionRepository;

/**
 * "Lend" and "Sell / swap" opened from a collection's page send which page it was. The page of a list of puzzles the
 * player does not (necessarily) have offers neither (CollectionType) - so a request from one is refused too. From
 * anywhere else both work as they always did.
 */
readonly final class OwnedListGuard
{
    public function __construct(
        private CollectionRepository $collectionRepository,
    ) {
    }

    /**
     * @param string $pageCollectionId as sent: empty or the main collection's marker = nothing to refuse
     * @throws NotPossibleOnThisList
     */
    public function assertHoldsOwnPuzzles(string $pageCollectionId): void
    {
        if (Uuid::isValid($pageCollectionId) === false) {
            return;
        }

        try {
            $collection = $this->collectionRepository->get($pageCollectionId);
        } catch (CollectionNotFound) {
            return;
        }

        if ($collection->type->countsAsOwned() === false) {
            throw new NotPossibleOnThisList();
        }
    }
}
