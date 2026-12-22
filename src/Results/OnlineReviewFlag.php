<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Something the review should look at in a participant's online entry (docs/features/online-competitions/README.md §7,
 * OnlineReviewAssessment): a code (online_rounds.review.flag.<code>), how many times, and for how many seconds in all
 * where that means something. Codes stored on the entry by other parts (OnlineEntry::$flags) come as they are.
 */
readonly final class OnlineReviewFlag implements \JsonSerializable
{
    // A Finished tap arrived long after its moment while other things of the phone kept arriving
    public const string ARRIVED_LATE = 'arrived_late';
    public const string CAMERA_LOST = 'camera_lost';
    public const string PAGE_HIDDEN = 'page_hidden';
    public const string OFFLINE = 'offline';
    // The page was (re)opened while the round ran on a device that was ready (stream RP, `page.reloaded`)
    public const string PAGE_RELOADED = 'page_reloaded';
    // More than one device sent for the entry
    public const string TAKEOVER = 'takeover';
    public const string SEVERAL_TAPS = 'several_taps';
    public const string TAP_AFTER_END = 'tap_after_end';
    // The phone showed the start only well after GO - it heard of it late, or its page was hidden (`start.seen`)
    public const string START_LATE = 'start_late';
    // A Finished tap later than the moment it reached the server - the phone's clock was wrong
    public const string CLOCK_AHEAD = 'clock_ahead';
    // A Finished tap measured on a clock that may be off by half a second or more (a slow connection); `seconds` null:
    // on a clock never synced at all, of a page that got ready by itself without the sync (ready-step.md) - never
    // confirmed automatically (OnlineAutoConfirmation)
    public const string CLOCK_UNSURE = 'clock_unsure';
    // Two devices (venue.md §4): a tap of another device earlier than the finish that did not move it - it arrived late,
    // or after the result was confirmed
    public const string EARLIER_TAP_ELSEWHERE = 'earlier_tap_elsewhere';

    // A camera round in which no device filmed (every one said it was only the Done button) - never confirmed automatically
    public const string NO_CAMERA = 'no_camera';
    // The Done of a camera round has no picture of its own and none from the 90 s before it (OnlineFinishPictures) - never
    // confirmed automatically; `seconds` is when in the round the last picture was taken (null: none in it)
    public const string NO_FINISH_PICTURES = 'no_finish_pictures';

    public function __construct(
        public string $code,
        public null|int $count = null,
        public null|int $seconds = null,
    ) {
    }

    /**
     * @return array{code: string, count: null|int, seconds: null|int}
     */
    public function jsonSerialize(): array
    {
        return [
            'code' => $this->code,
            'count' => $this->count,
            'seconds' => $this->seconds,
        ];
    }
}
