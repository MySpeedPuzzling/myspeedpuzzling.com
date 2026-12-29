<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeOpens;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * When the lounge of an online event opens (venue-parts.md §4 "As built: when it opens") - a choice of the "Stage and
 * spectators" card, under the event's StageLock like its switches (ChangeOnlineStageSettings)
 */
readonly final class ChangeLoungeOpens implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public LoungeOpens $opens,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
