<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One of the event's three Stage and Broadcast switches (the "Stage and spectators" card): a change names one switch
 * only, merged into the stored ones under the event's StageLock - two hosts turning two switches at once keep both
 */
enum StageSwitch: string
{
    case Spectators = 'spectators';
    case Broadcast = 'broadcast';
    case ScreenShare = 'screen_share';

    public function appliedTo(StageSwitches $switches, bool $on): StageSwitches
    {
        return match ($this) {
            self::Spectators => new StageSwitches($on, $switches->broadcastEnabled, $switches->stageScreenShare),
            self::Broadcast => new StageSwitches($switches->spectatorsAllowed, $on, $switches->stageScreenShare),
            self::ScreenShare => new StageSwitches($switches->spectatorsAllowed, $switches->broadcastEnabled, $on),
        };
    }
}
