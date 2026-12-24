<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\StageAct;
use SpeedPuzzling\Web\Value\StageActPolicy;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageRefusal;
use SpeedPuzzling\Web\Value\StageSwitches;

/**
 * Which act each kind of the day's stage takes (venue-parts.md §3 "As built: A0") - every act of StageAct is decided
 * for both kinds, so a new act cannot slip through without a line here
 */
final class StageActPolicyTest extends TestCase
{
    public function testTheStageChoosesNoSceneAndHasNoGoLive(): void
    {
        $off = StageSwitches::allOff();

        foreach ([StageAct::Scene, StageAct::GoLive, StageAct::OffAir] as $act) {
            self::assertSame(StageRefusal::SceneRetired, StageActPolicy::refusalFor(StageKind::Stage, $act, $off), $act->value);
        }

        foreach ([StageAct::Join, StageAct::Leave, StageAct::Slide, StageAct::Next, StageAct::Back, StageAct::SlideOff, StageAct::StopShare] as $act) {
            self::assertNull(StageActPolicy::refusalFor(StageKind::Stage, $act, $off), $act->value);
        }

        self::assertSame(StageRefusal::NotForThisStage, StageActPolicy::refusalFor(StageKind::Stage, StageAct::SeatOn, new StageSwitches(broadcastEnabled: true)));
        self::assertSame(StageRefusal::NotForThisStage, StageActPolicy::refusalFor(StageKind::Stage, StageAct::SeatOff, new StageSwitches(broadcastEnabled: true)));
    }

    public function testTheStageSharesAScreenOnlyWithTheSwitch(): void
    {
        self::assertSame(StageRefusal::ScreenShareOff, StageActPolicy::refusalFor(StageKind::Stage, StageAct::Share, StageSwitches::allOff()));
        self::assertNull(StageActPolicy::refusalFor(StageKind::Stage, StageAct::Share, new StageSwitches(stageScreenShare: true)));
        self::assertFalse(StageActPolicy::takes(StageKind::Stage, StageAct::Share, new StageSwitches(spectatorsAllowed: true, broadcastEnabled: true)));
    }

    public function testTheBroadcastTakesEveryActOnlyWhileItIsOn(): void
    {
        foreach (StageAct::cases() as $act) {
            self::assertSame(StageRefusal::BroadcastOff, StageActPolicy::refusalFor(StageKind::Broadcast, $act, StageSwitches::allOff()), $act->value);
            self::assertNull(StageActPolicy::refusalFor(StageKind::Broadcast, $act, new StageSwitches(broadcastEnabled: true)), $act->value);
        }
    }
}
