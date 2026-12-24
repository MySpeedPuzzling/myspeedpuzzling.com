<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The event's three switches of the Stage and the Broadcast (the Online timing page's "Stage and spectators" card,
 * OnlineStageSettings) as every reader takes them - all off for an event without a settings row
 */
final readonly class StageSwitches
{
    public function __construct(
        public bool $spectatorsAllowed = false,
        public bool $broadcastEnabled = false,
        public bool $stageScreenShare = false,
    ) {
    }

    public static function allOff(): self
    {
        return new self();
    }
}
