<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which act each kind of an event day's stage takes (venue-parts.md §3 "As built: A0") - the one rule SetOnlineStage
 * asks before it changes anything:
 * - **Stage (A)**: no scene is chosen and nobody goes live - joining is going on air - so `scene`, `go_live` and `off_air`
 *   are refused `scene_retired` (a stage page of the release before asks for them; it shows the state it gets back);
 *   `share` only while "Screen share on the stage" is on (`screen_share_off`); never a seat (`not_for_this_stage`);
 * - **Broadcast (B)**: every act, the seats too - only while the event's "Broadcast" switch is on (`broadcast_off`).
 * Join, Leave, the slides and Stop sharing are the Stage's as before.
 */
final readonly class StageActPolicy
{
    public static function refusalFor(StageKind $kind, StageAct $act, StageSwitches $switches): null|StageRefusal
    {
        if ($kind === StageKind::Broadcast) {
            return $switches->broadcastEnabled ? null : StageRefusal::BroadcastOff;
        }

        return match ($act) {
            StageAct::Scene, StageAct::GoLive, StageAct::OffAir => StageRefusal::SceneRetired,
            StageAct::Share => $switches->stageScreenShare ? null : StageRefusal::ScreenShareOff,
            StageAct::SeatOn, StageAct::SeatOff => StageRefusal::NotForThisStage,
            StageAct::Join, StageAct::Leave, StageAct::Slide, StageAct::Next, StageAct::Back, StageAct::SlideOff, StageAct::StopShare => null,
        };
    }

    /**
     * Whether the kind offers the act at all - the pages show a button only for these (with the switches of now)
     */
    public static function takes(StageKind $kind, StageAct $act, StageSwitches $switches): bool
    {
        return self::refusalFor($kind, $act, $switches) === null;
    }
}
