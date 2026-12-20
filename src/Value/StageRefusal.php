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
    // The slide is marked "Not before the start" and an online round of the event has not started yet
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

    public function translationKey(): string
    {
        return 'online_stage.refusal.' . $this->value;
    }
}
