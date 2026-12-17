<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SettleToDoItems;
use SpeedPuzzling\Web\Services\ToDoItems;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SettleToDoItemsHandler
{
    public function __construct(
        private ToDoItems $toDoItems,
    ) {
    }

    public function __invoke(SettleToDoItems $message): void
    {
        $this->toDoItems->settleResults($message->resultIds);
    }
}
