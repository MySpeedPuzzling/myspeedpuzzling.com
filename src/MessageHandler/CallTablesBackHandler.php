<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\CallTablesBack;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Call tables back" (venue-parts.md §4 "Moderation" 5), under the lounge's lock: every open table closes 30 s from now
 * (LoungeTables::CALL_BACK_MS, a countdown on its pages); an earlier call stands. Logged. Answers how many tables.
 */
#[AsMessageHandler]
readonly final class CallTablesBackHandler
{
    public function __construct(
        private LoungeDays $loungeDays,
        private LoungeTables $loungeTables,
        private LoungeLog $loungeLog,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(CallTablesBack $message): int
    {
        $day = $this->loungeDays->ofScope($message->competitionId, $message->scope);

        if ($day === null) {
            return 0;
        }

        $now = $this->clock->now();
        $open = $this->loungeTables->of($day);

        foreach ($open as $table) {
            $table['table']->callBack($now);
        }

        if ($open !== []) {
            $this->loungeLog->record($open[0]['table']->competition, $day->scope, OnlineModerationActionType::CallTablesBack, $message->hostPlayerId);
        }

        return count($open);
    }
}
