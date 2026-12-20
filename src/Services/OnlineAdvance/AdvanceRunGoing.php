<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Repository\OnlineAdvanceEventRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Is somebody at this run (docs/features/online-competitions/venue-parts.md §7 "One try")? While they are, no host ends it
 * for them - neither with another try nor with "solve it live". A run nobody will ever end (the page closed for good) is
 * the hosts' again once its time and AFTER_LIMIT_SECONDS are over, or when nothing has come for SILENT_SECONDS: a page that
 * films sends something every minute, one without a network may be silent that long - the hosts' question says so.
 */
readonly final class AdvanceRunGoing
{
    public const int SILENT_SECONDS = 30 * 60;
    // A Done of the last second, its undo, the pieces left, a network that comes back
    public const int AFTER_LIMIT_SECONDS = 15 * 60;

    public function __construct(
        private OnlineAdvanceRunRepository $runRepository,
        private OnlineAdvanceEventRepository $eventRepository,
        private OnlineEntryMediaRepository $mediaRepository,
        private ClockInterface $clock,
    ) {
    }

    public function isGoing(OnlineAdvanceRun $run): bool
    {
        if ($run->status !== OnlineAdvanceRunStatus::Running) {
            return false;
        }

        // Another try was given: nobody is at this one - unless they came back to it before they began the new one
        if ($run->anotherTryAt !== null && $this->runRepository->latestOf($run->onlineEntry->id->toString()) !== $run) {
            return false;
        }

        $nowMs = RoundClock::milliseconds($this->clock->now());

        return $run->hasRunOut($nowMs - self::AFTER_LIMIT_SECONDS * 1000) === false
            && $nowMs - $this->lastHeardOfMs($run) < self::SILENT_SECONDS * 1000;
    }

    /**
     * When the server last got anything of it - by its own clock, never the phone's
     */
    private function lastHeardOfMs(OnlineAdvanceRun $run): int
    {
        $last = $run->startedAtMs ?? 0;

        foreach ($this->eventRepository->ofRun($run->id->toString()) as $event) {
            $last = max($last, $event->receivedAtMs);
        }

        foreach ($this->mediaRepository->ofAdvanceRun($run->id->toString()) as $media) {
            $last = max($last, RoundClock::milliseconds($media->createdAt));
        }

        return $last;
    }
}
