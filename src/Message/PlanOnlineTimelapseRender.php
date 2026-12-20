<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Is a run's time-lapse video due (venue.md §5 "When a video is made")? Asked on `async` - cheap reads only - by
 * - a Done or the pieces at time-up (RecordOnlineEntryEventsHandler), delayed PlanOnlineTimelapseRenderHandler::AFTER_DONE_MS
 *   (3 minutes);
 * - the last chunk of a stopped capture, once verified (VerifyOnlineMediaHandler, `lastChunk`);
 * - the round's end, for everybody of the round (PlanOnlineTimelapsesOfRound).
 * The first that finds it due sends RenderOnlineTimelapse to the time-lapse worker; the others find the video there.
 */
readonly final class PlanOnlineTimelapseRender
{
    public function __construct(
        public string $onlineEntryId,
        public int $runStartedAtMs,
        // The last chunk is in: due only with nothing of the run still on its way
        public bool $lastChunk = false,
    ) {
    }
}
