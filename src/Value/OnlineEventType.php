<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a participant's phone reports (docs/features/online-competitions/README.md §5.6, implementation-plan.md §3.1).
 * An unknown type is refused, never fatal.
 */
enum OnlineEventType: string
{
    // The participant confirmed the photo screen of the welcome step. Until Jan's F7 (photos before 4 December 2026) that
    // was consent to the photos (Art. 6(1)(a) GDPR); for rounds after it the photos rest on legitimate interest and the
    // same event means "information acknowledged" - name and value kept (README §8)
    case ConsentGiven = 'consent.given';
    case DeviceReady = 'device.ready';
    case CountdownSeen = 'countdown.seen';
    case StartSeen = 'start.seen';
    case FinishCandidate = 'finish.candidate';
    case FinishButton = 'finish.button';
    case FinishButtonUndone = 'finish.button.undone';
    // "Not complete? Keep puzzling" after the undo window (`{eventId}` = the tap): the tap stays as evidence, but the
    // participant said it was not their finish - an automatic confirmation of it gives way to their next tap or to the
    // pieces they report at time-up (OnlineAutoConfirmation)
    case FinishButtonContinued = 'finish.button.continued';
    case CameraLost = 'camera.lost';
    case CameraBack = 'camera.back';
    case PageHidden = 'page.hidden';
    case PageVisible = 'page.visible';
    case NetworkOffline = 'network.offline';
    case NetworkOnline = 'network.online';
    case TimeUpPieces = 'timeup.pieces';
    // Extra time (docs/features/online-competitions/extra-time.md): "I have not finished" at time-up - the moment the
    // puzzler stopped (the pieces follow with `timeup.pieces`); within OnlineExtraTime::STOP_GRACE_MS after the limit it
    // counts as stopping at the limit. Its undo ("Back, I'm still going", `{eventId}` = the stop) takes it back, and with
    // it the pieces reported from the stop on (RecordOnlineEntryEventsHandler)
    case TimeUpStopped = 'timeup.stopped';
    case TimeUpStoppedUndone = 'timeup.stopped.undone';
    case MediaUploaded = 'media.uploaded';
    // Phase 2 (stream P2F): after "I'm ready" the phone's finish detector started or stopped watching the round
    case DetectorChanged = 'detector.changed';
    // Stream RP: the page was (re)opened while the round ran, on a device that was ready - a reload, a tab the
    // browser brought back, the link opened again; `goneMs` = how long the page was gone, when the device knows
    case PageReloaded = 'page.reloaded';
    // "Use only this device" (venue.md §4): this device and the ones it was paired with compete apart from now on - the
    // server forgets their pairing, both pages say so
    case DeviceUnpaired = 'device.unpaired';
}
