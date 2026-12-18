<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a participant's phone uploads: the evidence (docs/features/online-competitions/README.md §5.6 "Evidence photos")
 * - photos (periodic, empty mat, start, candidate, button, end) and the ±5 s finish bursts - and the pictures of the
 * person's time-lapse (venue.md §5): one `timelapse_chunk` = 20 pictures of a run, its own consent, limits and retention,
 * and the `timelapse_video` the server renders of them - never evidence (no review, control room, completeness check or finish rule reads it).
 */
enum OnlineMediaKind: string
{
    case Periodic = 'periodic';
    case EmptyMat = 'empty_mat';
    case Start = 'start';
    case Candidate = 'candidate';
    case Button = 'button';
    case Burst = 'burst';
    case End = 'end';
    case TimelapseChunk = 'timelapse_chunk';
    // The video the time-lapse worker made of a run's chunks (venue.md §5, OnlineTimelapseVideo) - the server's, never a
    // phone's upload (rendered()), pruned after 30 days
    case TimelapseVideo = 'timelapse_video';

    /**
     * A photo of the finished (or, at time-up, unfinished) puzzle - what the completeness check judges (README §5.8,
     * Phase 3): a finish candidate's, a Finished tap's, the end photo
     */
    public function isFinishPhoto(): bool
    {
        return $this === self::Candidate || $this === self::Button || $this === self::End;
    }

    /**
     * The time-lapse (venue.md §5): its pictures and its video - not evidence
     */
    public function isTimelapse(): bool
    {
        return $this === self::TimelapseChunk || $this === self::TimelapseVideo;
    }

    /**
     * Made by the server, never uploaded by a phone: the API refuses it as an unknown kind
     */
    public function isRendered(): bool
    {
        return $this === self::TimelapseVideo;
    }

    /**
     * The time-lapse's kinds, for a statement's `kind IN (…)`
     *
     * @return list<string>
     */
    public static function timelapseValues(): array
    {
        return [self::TimelapseChunk->value, self::TimelapseVideo->value];
    }

    /**
     * The kinds that are evidence (everything but the time-lapse)
     *
     * @return list<self>
     */
    public static function evidence(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $kind): bool => $kind->isTimelapse() === false));
    }
}
