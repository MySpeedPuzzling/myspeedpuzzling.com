<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\CopyPuzzlesToCollection;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\CollectionItemRows;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The selected puzzles stay in the source and are added to the target too, with the source item's added date and
 * comment, and - through CollectionItemRows::copy() - the owner's own values, the number of copies and the photos of the
 * copy (docs/features/custom-fields.md "Collection items", docs/features/collections/home-collection/README.md).
 * Puzzles the target already holds are skipped; so are puzzles no longer in the source and secret puzzles (nothing
 * personal is recorded on one before its reveal - SecretPuzzleAccess).
 */
#[AsMessageHandler]
readonly final class CopyPuzzlesToCollectionHandler
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private CollectionItemRows $collectionItemRows,
        private ClockInterface $clock,
        private IdLock $idLock,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(CopyPuzzlesToCollection $message): SelectedPuzzlesOutcome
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
        $copied = 0;
        // Finished in the target and wanted there once more: the puzzle is on the list again, like a new copy
        $reopened = 0;
        $secret = 0;
        /** @var list<array{CollectionItem, CollectionItem}> $copies */
        $copies = [];

        foreach ($sourceItems as $puzzleId => $item) {
            if (isset($targetItems[$puzzleId])) {
                if ($targetItems[$puzzleId]->isOpen() === false) {
                    $targetItems[$puzzleId]->openAgain($this->clock->now());
                    $reopened++;
                }

                continue;
            }

            try {
                $this->secretPuzzleAccess->assertPuzzleWritableBy($item->puzzle, $message->playerId);
            } catch (PuzzleNotRevealedYet) {
                $secret++;
                continue;
            }

            $copy = new CollectionItem(
                id: Uuid::uuid7(),
                collection: $target,
                player: $player,
                puzzle: $item->puzzle,
                comment: $item->comment,
                addedAt: $item->addedAt,
            );

            // It keeps the source's added date, but waits on this list from now on
            $copy->startsWaiting($this->clock->now());
            $this->collectionItemRepository->save($copy);
            $copies[] = [$item, $copy];
            $copied++;
        }

        // The owner's own fields, the copies and the photos are about the puzzle: the copy starts with what the source holds
        $this->collectionItemRows->copy($copies);

        return new SelectedPuzzlesOutcome(
            changed: $copied + $reopened,
            alreadyThere: count($targetItems) - $reopened,
            skipped: count($puzzleIds) - count($sourceItems) + $secret,
        );
    }
}
