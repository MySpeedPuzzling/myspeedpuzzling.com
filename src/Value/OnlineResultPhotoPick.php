<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\OnlineEntryMedia;

/**
 * Which still of a finish becomes the result's photo (docs/features/online-competitions/venue-parts.md §1 "The photo",
 * venue.md product decisions: "the sharpest full-size still 1-4 s after the tap (hands off the puzzle)") - from the
 * evidence the phone uploads already, nothing new captured:
 *
 * 1. a frame of a finish burst captured 1-4 s after the finish moment - the one with the most bytes: every frame of a
 *    burst is the same camera, size and JPEG quality, so the larger file holds more detail (a blurred or shaken frame
 *    compresses smaller). Cheap and the same answer every time - no decoding on the server;
 * 2. else the Finished tap's own photo nearest after the moment (up to 5 s);
 * 3. else the latest end photo (taken when the round ended - also the photo of an unfinished result, which has no
 *    finish moment).
 *
 * Only what the server verified is a candidate (the caller hands the verified ones); null = no photo, and the window
 * shows no empty place.
 */
final class OnlineResultPhotoPick
{
    public const int FRAME_FROM_MS = 1000;
    public const int FRAME_UNTIL_MS = 4000;
    public const int BUTTON_WITHIN_MS = 5000;

    /**
     * @param list<OnlineEntryMedia> $media the entry's verified stills around the finish
     * @param null|int $momentMs the confirmed finish moment (epoch ms); null for an unfinished result
     */
    public static function from(array $media, null|int $momentMs): null|OnlineResultStill
    {
        if ($momentMs !== null) {
            $best = null;
            $bestLength = -1;
            $bestCapture = PHP_INT_MAX;

            foreach ($media as $item) {
                if ($item->kind !== OnlineMediaKind::Burst || $item->manifest === null) {
                    continue;
                }

                foreach ($item->manifest as $frame) {
                    $capture = (int) round((float) $frame['captureMs']);
                    $after = $capture - $momentMs;
                    $length = (int) $frame['length'];
                    $offset = (int) $frame['offset'];

                    if ($after < self::FRAME_FROM_MS || $after > self::FRAME_UNTIL_MS || $length <= 0 || $offset < 0) {
                        continue;
                    }

                    // A frame that does not lie inside the verified object is no frame
                    if ($item->verifiedBytes !== null && $offset + $length > $item->verifiedBytes) {
                        continue;
                    }

                    if ($length > $bestLength || ($length === $bestLength && $capture < $bestCapture)) {
                        $best = new OnlineResultStill($item, $offset, $length);
                        $bestLength = $length;
                        $bestCapture = $capture;
                    }
                }
            }

            if ($best !== null) {
                return $best;
            }

            $button = null;

            foreach ($media as $item) {
                $after = $item->takenMs - $momentMs;

                if ($item->kind === OnlineMediaKind::Button && $after >= 0 && $after <= self::BUTTON_WITHIN_MS) {
                    if ($button === null || $item->takenMs < $button->takenMs) {
                        $button = $item;
                    }
                }
            }

            if ($button !== null) {
                return new OnlineResultStill($button);
            }
        }

        $end = null;

        foreach ($media as $item) {
            if ($item->kind === OnlineMediaKind::End && ($end === null || $item->takenMs >= $end->takenMs)) {
                $end = $item;
            }
        }

        return $end !== null ? new OnlineResultStill($end) : null;
    }
}
