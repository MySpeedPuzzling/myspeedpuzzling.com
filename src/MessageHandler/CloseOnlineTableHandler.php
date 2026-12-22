<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\CloseOnlineTable;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host closes one open table at once (F3) - logged. A table closed meanwhile (or of another day) changes nothing.
 * Answers whether it closed; the caller signals the venue and queues the table's room to be emptied
 * (LoungeRemoval::fromTables()).
 */
#[AsMessageHandler]
readonly final class CloseOnlineTableHandler
{
    public function __construct(
        private LoungeDays $loungeDays,
        private LoungeTables $loungeTables,
        private LoungeLog $loungeLog,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(CloseOnlineTable $message): bool
    {
        $day = $this->loungeDays->ofScope($message->competitionId, $message->scope);

        if ($day === null) {
            return false;
        }

        foreach ($this->loungeTables->of($day) as $open) {
            if ($open['table']->id->toString() !== strtolower($message->tableId)) {
                continue;
            }

            $open['table']->close($this->clock->now());
            $this->loungeLog->record($open['table']->competition, $day->scope, OnlineModerationActionType::CloseTable, $message->hostPlayerId);

            return true;
        }

        return false;
    }
}
