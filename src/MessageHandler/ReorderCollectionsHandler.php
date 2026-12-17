<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ReorderCollections;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Value\CollectionOrder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Saves the order the page shows. Free for everybody: a lapsed member keeps their collections and may arrange them.
 *
 * The page may be old: an id that is not a collection of this player (deleted in another tab, or somebody else's) means
 * nothing, and a collection the page did not know goes where new ones go, right under the main one (CollectionOrder).
 */
#[AsMessageHandler]
readonly final class ReorderCollectionsHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private CollectionRepository $collectionRepository,
        private IdLock $idLock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(ReorderCollections $message): void
    {
        // Two tabs at once: the second one waits and then reads the place the first one gave the main collection
        $this->idLock->lockUntilCommit(Uuid::fromString($message->playerId));
        $player = $this->playerRepository->get($message->playerId);

        $named = array_map(strtolower(...), $message->order);

        // A list without the main one can only be a broken one - it stays on top
        if (in_array(CollectionOrder::MAIN, $named, true) === false) {
            array_unshift($named, CollectionOrder::MAIN);
        }

        $positions = [];
        $position = 0;

        foreach (array_unique($named) as $id) {
            $position++;

            if ($id === CollectionOrder::MAIN) {
                $player->placeMainCollection($position);
            } elseif (Uuid::isValid($id)) {
                $positions[$id] = $position;
            }
        }

        $this->collectionRepository->arrange($player, $positions);
    }
}
