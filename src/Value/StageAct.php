<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A host's click on the stage page (docs/features/online-competitions/venue-parts.md §3) - SetOnlineStage. The form
 * field is `act`, never `action` (a field named like a form property stands in for it in the browser).
 */
enum StageAct: string
{
    // Another scene (StageScene)
    case Scene = 'scene';
    case GoLive = 'go_live';
    // Mutes every host for everybody at once - slides and results go on
    case OffAir = 'off_air';
    // The clicking host on air, first - they speak now
    case Join = 'join';
    // The clicking host off the stage
    case Leave = 'leave';
    // A slide on air (and the scene Presentation)
    case Slide = 'slide';
    case Next = 'next';
    case Back = 'back';
    // The clicking host's screen on the stage (and the scene Presentation) - another host's only with `replace`
    case Share = 'share';
    case StopShare = 'stop_share';
}
