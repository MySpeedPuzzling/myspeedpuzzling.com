<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;
use SpeedPuzzling\Web\Value\StageSource;

/**
 * The Broadcast director's choice beside the scene (venue-parts.md §3 "As built: B"), for the day of `scope`: one overlay
 * on or off (`overlay` + `on`: BroadcastOverlays::NAMES), or one host or guest of the Stage hidden from the Broadcast or
 * shown again (`source` + `on` = shown). One change per message, merged into what is stored - two directors at once keep
 * both. Refused while the event's Broadcast is off (StageRefusal::BroadcastOff). Under the event's StageLock.
 */
readonly final class ChangeBroadcastShow implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $playerId,
        public bool $on,
        public null|string $overlay = null,
        public null|StageSource $source = null,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
