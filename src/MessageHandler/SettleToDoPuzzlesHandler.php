<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SettleToDoPuzzles;
use SpeedPuzzling\Web\Services\ToDoItems;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SettleToDoPuzzlesHandler
{
    public function __construct(
        private ToDoItems $toDoItems,
    ) {
    }

    public function __invoke(SettleToDoPuzzles $message): void
    {
        $this->toDoItems->settlePuzzles($message->playerId, $message->puzzleIds);
    }
}
