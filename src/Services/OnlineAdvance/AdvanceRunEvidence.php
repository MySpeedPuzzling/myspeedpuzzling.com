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
use SpeedPuzzling\Web\Value\OnlineFinishRule;
use SpeedPuzzling\Web\Value\OnlineMediaKind;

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
        $moments = self::moments($run, $chunks, $outcome);
        $gaps = $this->gaps($run, $moments, $outcome);
        $pictures = ['arrived' => count($moments), 'expected' => self::expected($run, $outcome)];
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
     * How many pictures the solve makes at the pace its phone was given
     */
    private static function expected(OnlineAdvanceRun $run, OnlineAdvanceOutcome $outcome): int
    {
        if ($run->startedAtMs === null || $run->endsAtMs === null) {
            return 0;
        }

        return intdiv(
            max(0, ($outcome->finish->momentMs ?? $run->endsAtMs) - $run->startedAtMs),
            self::frameEveryMs(intdiv($run->endsAtMs - $run->startedAtMs, 60_000)),
        );
    }

    /**
     * When the arrived pictures of the solve were taken, in order - from the start to Done (or the end of the time)
     *
     * @param list<OnlineEntryMedia> $chunks
     * @return list<int>
     */
    private static function moments(OnlineAdvanceRun $run, array $chunks, OnlineAdvanceOutcome $outcome): array
    {
        $until = $outcome->finish->momentMs ?? $run->endsAtMs;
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
    private function gaps(OnlineAdvanceRun $run, array $moments, OnlineAdvanceOutcome $outcome): array
    {
        if ($run->startedAtMs === null || $run->endsAtMs === null) {
            return [];
        }

        $gaps = [];
        $last = $run->startedAtMs;

        foreach ([...$moments, $outcome->finish->momentMs ?? $run->endsAtMs] as $moment) {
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
