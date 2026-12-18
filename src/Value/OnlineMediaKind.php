<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a participant's phone uploads: the evidence (docs/features/online-competitions/README.md §5.6 "Evidence photos")
 * - photos (periodic, empty mat, start, candidate, button, end) and the ±5 s finish bursts - and the pictures of the
 * person's time-lapse (venue.md §5): one `timelapse_chunk` = 20 pictures of a run, its own consent, limits and retention,
 * never evidence (no review, control room, completeness check or finish rule reads it).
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

    /**
     * A photo of the finished (or, at time-up, unfinished) puzzle - what the completeness check judges (README §5.8,
     * Phase 3): a finish candidate's, a Finished tap's, the end photo
     */
    public function isFinishPhoto(): bool
    {
        return $this === self::Candidate || $this === self::Button || $this === self::End;
    }

    /**
     * Time-lapse pictures (venue.md §5) - not evidence
     */
    public function isTimelapse(): bool
    {
        return $this === self::TimelapseChunk;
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
