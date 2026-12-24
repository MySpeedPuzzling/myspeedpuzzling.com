<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a host's click on the stage or the slides changed nothing (venue-parts.md §3) - the translation key is
 * `online_stage.refusal.<value>`
 */
enum StageRefusal: string
{
    // The click was made on an older state of the stage - the page shows the new one
    case Outdated = 'outdated';
    // The slide is marked "Not before the start" and no online round of the day has started yet
    case NotBeforeStart = 'not_before_start';
    case UnknownSlide = 'unknown_slide';
    case NoSlides = 'no_slides';
    // Another host shares a screen - replace it only when asked to
    case ScreenTaken = 'screen_taken';
    case TooManySlides = 'too_many_slides';
    case SlideUnreadable = 'slide_unreadable';
    // OnlineSlideFiles::MAX_PIXELS - readable, only too large: the message names the limit (%limit% megapixels)
    case SlideTooManyPixels = 'slide_too_many_pixels';
    // The upload's id belongs to another event's slide (a forged or broken page) - nothing is added
    case SlideNotAdded = 'slide_not_added';
    case UnknownDay = 'unknown_day';
    // The Stage (A) chooses no scene and has no Go live / Off air any more: joining is going on air (StageActPolicy) - a page
    // of the release before asked for one
    case SceneRetired = 'scene_retired';
    // "Screen share on the stage" is off for the event (OnlineStageSettings)
    case ScreenShareOff = 'screen_share_off';
    // The event's "Broadcast" switch is off: no broadcast act, no program link
    case BroadcastOff = 'broadcast_off';
    // An act the kind does not take (a seat on the Stage), or a seat that is not the day's
    case NotForThisStage = 'not_for_this_stage';
    // Commentator seats (B3, OnlineBroadcastSeatRepository::MAX_SEATS_A_DAY): the day's seats are taken
    case SeatsFull = 'seats_full';
    // This host has a seat on that day already
    case AlreadySeated = 'already_seated';
    // A seat needs a label (a link seat always; a host's when their profile is private)
    case SeatLabelMissing = 'seat_label_missing';
    // Not one of the event's hosts in its video rooms
    case NotAHost = 'not_a_host';

    public function translationKey(): string
    {
        return 'online_stage.refusal.' . $this->value;
    }
}
