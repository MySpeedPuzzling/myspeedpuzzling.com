<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\MovePuzzlesToCollection;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\CollectionItemRows;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Two statements for any selection: the selected items of the source, then which of their puzzles the target holds
 * (a third when the target holds some: the photos of the items becoming one). A moved item keeps its id, added date
 * and comment; one the target already holds only leaves the source, after CollectionItemRows::becomeOne() handed what
 * it holds to the staying item. A puzzle no longer in the source (moved from another tab) is skipped, not an error -
 * the whole move is one transaction.
 */
#[AsMessageHandler]
readonly final class MovePuzzlesToCollectionHandler
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private CollectionItemRows $collectionItemRows,
        private ClockInterface $clock,
        private IdLock $idLock,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(MovePuzzlesToCollection $message): SelectedPuzzlesOutcome
    {
        $player = $this->playerRepository->get($message->playerId);
        $source = $this->collectionRepository->getOwnedBy($message->sourceCollectionId, $player);
        $target = $this->collectionRepository->getOwnedBy($message->targetCollectionId, $player);
        $puzzleIds = array_unique($message->puzzleIds);

        if ($source === $target) {
            return new SelectedPuzzlesOutcome(changed: 0, skipped: count($puzzleIds));
        }

        // Somebody it is shared with may be adding one of the puzzles right now (AddPuzzleToSharedCollectionHandler)
        if ($target !== null) {
            $this->idLock->lockUntilCommit($target->id);
        }

        $sourceItems = $this->collectionItemRepository->findByCollectionPlayerAndPuzzles($source, $player, $puzzleIds);
        $targetItems = $this->collectionItemRepository->findByCollectionPlayerAndPuzzles($target, $player, array_keys($sourceItems));

        /** @var list<array{CollectionItem, CollectionItem}> $becomingOne */
        $becomingOne = [];
        $reopened = 0;

        foreach ($sourceItems as $puzzleId => $item) {
            if (isset($targetItems[$puzzleId])) {
                $becomingOne[] = [$targetItems[$puzzleId], $item];

                // Finished in the target and wanted there once more
                if ($targetItems[$puzzleId]->isOpen() === false) {
                    $targetItems[$puzzleId]->openAgain($this->clock->now());
                    $reopened++;
                }

                continue;
            }

            $item->moveTo($target, $this->clock->now());
        }

        // The two items become one: the owner's own values fill the staying item's gaps, it keeps the larger number of
        // copies and takes the leaving item's photos - before the leaving item is deleted
        $this->collectionItemRows->becomeOne($becomingOne);

        foreach ($becomingOne as [, $leaving]) {
            $this->collectionItemRepository->delete($leaving);
        }

        return new SelectedPuzzlesOutcome(
            changed: count($sourceItems) - count($targetItems) + $reopened,
            alreadyThere: count($targetItems) - $reopened,
            skipped: count($puzzleIds) - count($sourceItems),
        );
    }
}
