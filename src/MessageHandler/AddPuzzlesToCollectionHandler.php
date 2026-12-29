<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\PuzzlesIntoCollection;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\MultiscanBatchRejected;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\AddPuzzlesToCollection;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Value\MultiscanAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddPuzzlesToCollectionHandler
{
    public function __construct(
        private MultiscanBatchGuard $guard,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private CollectionRepository $collectionRepository,
        private PuzzlesIntoCollection $puzzlesIntoCollection,
        private SecretPuzzleAccess $secretPuzzleAccess,
    ) {
    }

    /**
     * @throws MultiscanBatchRejected
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     * @throws CollectionNotFound
     */
    public function __invoke(AddPuzzlesToCollection $message): void
    {
        // A secret competition puzzle takes nothing personal before its reveal - from anybody (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertAllWritableBy($message->puzzleIds, $message->playerId);

        $player = $this->playerRepository->get($message->playerId);
        $collection = null;

        if ($message->collectionId !== null) {
            $collection = $this->collectionRepository->get($message->collectionId);

            if ($collection->player->id->equals($player->id) === false) {
                throw new CollectionNotFound();
            }
        }

        // Validate everything first (one puzzle refused refuses all), write afterwards
        $puzzles = $this->puzzleRepository->getMany($message->puzzleIds);

        $this->guard->check(MultiscanAction::AddToLibrary, $message->playerId, $message->puzzleIds, $message->collectionId);

        // In the order they were picked
        $this->puzzlesIntoCollection->add(
            $player,
            $collection,
            $puzzles,
            $message->comment,
        );
    }
}
