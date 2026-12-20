<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineAdvanceEvent;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Repository\OnlineAdvanceEventRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Value\OnlineAdvanceOutcome;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineFinishRule;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The pictures of a run of a solve recorded in advance, and what a host must look at before accepting it
 * (docs/features/online-competitions/venue-parts.md §7) - for the hosts' page and the decision alike, so nothing is
 * accepted that the page did not say.
 */
readonly final class AdvanceRunEvidence
{
    // A picture every 3 seconds as in a live round, slower in a long one: never more than this of one run (the video's
    // own limit of size, and a host's patience)
    private const int MAX_FRAMES = 4_000;
    private const int FRAME_EVERY_MS = 3_000;
    // Without a picture for longer than this it is a hole the host's timeline shows (a chunk lost, the camera away, the page
    // hidden) - and from NEEDS_A_LOOK_MS one the host confirms having looked at
    private const int HOLE_MS = 15_000;
    private const int NEEDS_A_LOOK_MS = 30_000;
    // Holes too small to list, but too many: fewer pictures than this share of what the run's length makes
    private const float ENOUGH_PICTURES = 0.9;
    // Two devices filming at once take a picture each: what comes sooner than this share of the pace is the same moment again
    private const float ANOTHER_MOMENT = 0.8;
    // Pictures of one bundle (timelapse.js FRAMES_PER_ADVANCE_CHUNK)
    public const int FRAMES_PER_BUNDLE = 10;
    // A solve that goes on: a full bundle needs this long to arrive - the bundle itself fills at the run's own pace
    private const int UPLOAD_MS = 60_000;
    // As for a live round's automatic result (OnlineFinishPictures): a picture this close before the finish
    private const int NEAR_FINISH_MS = 90_000;
    // Reported by the phone and not yet found in the store: VerifyOnlineMedia tries for about 40 minutes (the `async`
    // transport's retries) - after that it never comes
    public const int CHECKED_WITHIN_SECONDS = 45 * 60;

    public const string LOOK_BOX_CHECKING = 'box_checking';
    public const string LOOK_BOX_MISSING = 'box_missing';
    public const string LOOK_PICTURES_CHECKING = 'pictures_checking';
    public const string LOOK_GAPS = 'gaps';
    public const string LOOK_NO_FINISH_PICTURE = 'no_finish_pictures';
    public const string LOOK_MISSING = 'missing_pictures';

    public function __construct(
        private OnlineEntryMediaRepository $mediaRepository,
        private OnlineAdvanceEventRepository $eventRepository,
        private ClockInterface $clock,
    ) {
    }

    public static function frameEveryMs(null|int $minutesLimit): int
    {
        return max(self::FRAME_EVERY_MS, (int) ceil(($minutesLimit ?? OnlineAdvanceRun::NO_LIMIT_MINUTES) * 60_000 / self::MAX_FRAMES));
    }

    /**
     * Only what the store really has (verified): the phone's own word counts for nothing here
     *
     * @return array{box: null|OnlineEntryMedia, finish: null|OnlineEntryMedia, chunks: list<OnlineEntryMedia>, gaps: list<array{fromMs: int, toMs: int}>, pictures: array{arrived: int, expected: int}, outcome: OnlineAdvanceOutcome, events: list<OnlineAdvanceEvent>, looks: list<string>}
     */
    public function of(OnlineAdvanceRun $run): array
    {
        $events = $this->eventRepository->ofRun($run->id->toString());
        $outcome = OnlineAdvanceOutcome::of($run, $events);
        $all = $this->mediaRepository->ofAdvanceRun($run->id->toString());
        $stillChecked = $this->clock->now()->modify(sprintf('-%d seconds', self::CHECKED_WITHIN_SECONDS));
        $box = null;
        $boxChecking = false;
        $picturesChecking = false;
        $chunks = [];

        foreach ($all as $media) {
            // A box shown with an earlier code proves nothing (OnlineAdvanceRun::renewCode)
            $isBox = $media->kind === OnlineMediaKind::Start && $media->createdAt >= $run->codeMadeAt;
            $isChunk = $media->kind === OnlineMediaKind::TimelapseChunk && $media->manifest !== null && $media->manifest !== [];

            if ($media->abandonedAt !== null) {
                continue;
            }

            if ($media->verifiedBytes === null) {
                $checking = $media->uploadedAtMs !== null && $media->createdAt > $stillChecked;
                $boxChecking = $boxChecking || ($checking && $isBox);
                $picturesChecking = $picturesChecking || ($checking && $isChunk);
            } elseif ($isBox) {
                $box = $media;
            } elseif ($isChunk) {
                $chunks[] = $media;
            }
        }

        $finish = self::finishPictureOf($outcome, $all);
        $until = $this->filmedUntil($run, $outcome);
        $moments = self::moments($run, $chunks, $until);
        $gaps = self::gaps($run, $moments, $until);
        $pictures = self::pictures($run, $moments, $until);
        $looks = [];

        if ($box === null) {
            $looks[] = $boxChecking ? self::LOOK_BOX_CHECKING : self::LOOK_BOX_MISSING;
        }

        $looks = [...$looks, ...$outcome->looks];

        if ($picturesChecking) {
            $looks[] = self::LOOK_PICTURES_CHECKING;
        }

        if (array_any($gaps, static fn (array $gap): bool => $gap['toMs'] - $gap['fromMs'] >= self::NEEDS_A_LOOK_MS)) {
            $looks[] = self::LOOK_GAPS;
        }

        if ($outcome->finish !== null && $this->hasPictureNear($outcome->finish->momentMs, $chunks, $finish) === false) {
            $looks[] = self::LOOK_NO_FINISH_PICTURE;
        }

        if ($pictures['arrived'] < $pictures['expected'] * self::ENOUGH_PICTURES) {
            $looks[] = self::LOOK_MISSING;
        }

        return ['box' => $box, 'finish' => $finish, 'chunks' => $chunks, 'gaps' => $gaps, 'pictures' => $pictures, 'outcome' => $outcome, 'events' => $events, 'looks' => $looks];
    }

    /**
     * The photo that shows the finished puzzle - the hosts' page and the profile (AdvanceRunRelease) show the same one
     */
    public function finishPicture(OnlineAdvanceRun $run): null|OnlineEntryMedia
    {
        return self::finishPictureOf(
            OnlineAdvanceOutcome::of($run, $this->eventRepository->ofRun($run->id->toString())),
            $this->mediaRepository->ofAdvanceRun($run->id->toString()),
        );
    }

    /**
     * The photo of the Done that counts and no other one (a tap taken back has its photo too) - without a Done the one
     * taken when the time was up
     *
     * @param list<OnlineEntryMedia> $media the oldest first
     */
    private static function finishPictureOf(OnlineAdvanceOutcome $outcome, array $media): null|OnlineEntryMedia
    {
        $eventId = $outcome->finish?->eventId;

        return array_find(array_reverse($media), static fn (OnlineEntryMedia $one): bool => $one->verifiedBytes !== null
            && $one->abandonedAt === null
            && ($eventId === null
                ? $one->kind === OnlineMediaKind::End
                : $one->kind === OnlineMediaKind::Button && $one->relatedEventId?->toString() === $eventId));
    }

    /**
     * Until when pictures can be missed: Done, else the end of the time - and of a solve that goes on only what has had the
     * time to arrive, so nobody is told of a hole that lies in the future
     */
    private function filmedUntil(OnlineAdvanceRun $run, OnlineAdvanceOutcome $outcome): null|int
    {
        if ($run->startedAtMs === null || $run->endsAtMs === null) {
            return null;
        }

        if ($outcome->finish !== null) {
            return $outcome->finish->momentMs;
        }

        return $run->status === OnlineAdvanceRunStatus::Running
            ? max($run->startedAtMs, min($run->endsAtMs, RoundClock::milliseconds($this->clock->now()) - self::paceOf($run->startedAtMs, $run->endsAtMs) * self::FRAMES_PER_BUNDLE - self::UPLOAD_MS))
            : $run->endsAtMs;
    }

    /**
     * A picture every so many ms: as the run's own phone was told at its start
     */
    private static function paceOf(int $startedAtMs, int $endsAtMs): int
    {
        return self::frameEveryMs(intdiv($endsAtMs - $startedAtMs, 60_000));
    }

    /**
     * How many pictures the solve makes at the pace its phone was given, and how many of those moments arrived - from
     * whichever device
     *
     * @param list<int> $moments
     * @return array{arrived: int, expected: int}
     */
    private static function pictures(OnlineAdvanceRun $run, array $moments, null|int $until): array
    {
        if ($run->startedAtMs === null || $run->endsAtMs === null || $until === null) {
            return ['arrived' => 0, 'expected' => 0];
        }

        $everyMs = self::paceOf($run->startedAtMs, $run->endsAtMs);
        $expected = intdiv(max(0, $until - $run->startedAtMs), $everyMs);
        $arrived = 0;
        $last = null;

        foreach ($moments as $moment) {
            if ($last === null || $moment - $last >= $everyMs * self::ANOTHER_MOMENT) {
                $arrived++;
                $last = $moment;
            }
        }

        return ['arrived' => min($arrived, $expected), 'expected' => $expected];
    }

    /**
     * When the arrived pictures of the solve were taken, in order
     *
     * @param list<OnlineEntryMedia> $chunks
     * @return list<int>
     */
    private static function moments(OnlineAdvanceRun $run, array $chunks, null|int $until): array
    {
        $moments = [];

        foreach ($chunks as $chunk) {
            foreach ($chunk->manifest ?? [] as $frame) {
                $moment = (int) $frame['captureMs'];

                if ($run->startedAtMs !== null && $moment >= $run->startedAtMs && $moment < $until) {
                    $moments[$moment] = $moment;
                }
            }
        }

        sort($moments);

        return $moments;
    }

    /**
     * @param list<int> $moments
     * @return list<array{fromMs: int, toMs: int}> the stretches of the solve nothing was filmed in - also before the first
     *         picture and between the last one and Done
     */
    private static function gaps(OnlineAdvanceRun $run, array $moments, null|int $until): array
    {
        if ($run->startedAtMs === null || $until === null) {
            return [];
        }

        $gaps = [];
        $last = $run->startedAtMs;

        foreach ([...$moments, $until] as $moment) {
            if ($moment - $last > self::HOLE_MS) {
                $gaps[] = ['fromMs' => $last, 'toMs' => $moment];
            }

            $last = $moment;
        }

        return $gaps;
    }

    /**
     * @param list<OnlineEntryMedia> $chunks
     */
    private function hasPictureNear(int $finishMs, array $chunks, null|OnlineEntryMedia $finish): bool
    {
        if ($finish !== null && abs($finish->takenMs - $finishMs) <= self::NEAR_FINISH_MS) {
            return true;
        }

        foreach ($chunks as $chunk) {
            foreach ($chunk->manifest ?? [] as $frame) {
                if ($frame['captureMs'] >= $finishMs - self::NEAR_FINISH_MS && $frame['captureMs'] <= $finishMs + OnlineFinishRule::UNDO_WINDOW_MS) {
                    return true;
                }
            }
        }

        return false;
    }
}
