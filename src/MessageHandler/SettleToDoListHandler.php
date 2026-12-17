<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\SettleToDoList;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\ToDoItems;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SettleToDoListHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private ToDoItems $toDoItems,
    ) {
    }

    public function __invoke(SettleToDoList $message): void
    {
        try {
            $list = $this->collectionRepository->get($message->collectionId);
        } catch (CollectionNotFound) {
            // Deleted meanwhile
            return;
        }

        // Switched to another type meanwhile
        if ($list->type->finishesWhenSolved() === false) {
            return;
        }

        if ($message->puzzleIds === null) {
            $this->toDoItems->settleList($list);

            return;
        }

        $this->toDoItems->settlePuzzles($list->player->id->toString(), $message->puzzleIds);
    }
}
