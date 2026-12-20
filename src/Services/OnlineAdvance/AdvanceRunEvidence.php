<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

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
    // Without a picture for longer than this the host is told (a chunk lost, the camera away, the page hidden)
    private const int GAP_MS = 60_000;
    // As for a live round's automatic result (OnlineFinishPictures): a picture this close before the finish
    private const int NEAR_FINISH_MS = 90_000;

    public const string LOOK_GAPS = 'gaps';
    public const string LOOK_NO_FINISH_PICTURE = 'no_finish_pictures';
    public const string LOOK_MISSING = 'missing_pictures';

    public function __construct(
        private OnlineEntryMediaRepository $mediaRepository,
        private OnlineAdvanceEventRepository $eventRepository,
    ) {
    }

    public static function frameEveryMs(null|int $minutesLimit): int
    {
        return max(self::FRAME_EVERY_MS, (int) ceil(($minutesLimit ?? OnlineAdvanceRun::NO_LIMIT_MINUTES) * 60_000 / self::MAX_FRAMES));
    }

    /**
     * @return array{box: null|OnlineEntryMedia, finish: null|OnlineEntryMedia, chunks: list<OnlineEntryMedia>, gaps: list<array{fromMs: int, toMs: int}>, outcome: OnlineAdvanceOutcome, events: list<OnlineAdvanceEvent>, looks: list<string>}
     */
    public function of(OnlineAdvanceRun $run): array
    {
        $events = $this->eventRepository->ofRun($run->id->toString());
        $outcome = OnlineAdvanceOutcome::of($run, $events);
        $box = null;
        $finish = null;
        $chunks = [];

        foreach ($this->mediaRepository->ofAdvanceRun($run->id->toString()) as $media) {
            if ($media->verifiedBytes === null || $media->abandonedAt !== null) {
                continue;
            }

            if ($media->kind === OnlineMediaKind::Start) {
                $box = $media;
            } elseif ($media->kind === OnlineMediaKind::TimelapseChunk && $media->manifest !== null && $media->manifest !== []) {
                $chunks[] = $media;
            } elseif ($media->kind === OnlineMediaKind::Button || $media->kind === OnlineMediaKind::End) {
                // The photo of the Done that counts, else the latest
                if ($finish === null || $finish->relatedEventId?->toString() !== $outcome->finish?->eventId) {
                    $finish = $media;
                }
            }
        }

        $gaps = $this->gaps($run, $chunks, $outcome);
        $looks = $outcome->looks;

        if ($gaps !== []) {
            $looks[] = self::LOOK_GAPS;
        }

        if ($outcome->finish !== null && $this->hasPictureNear($outcome->finish->momentMs, $chunks, $finish) === false) {
            $looks[] = self::LOOK_NO_FINISH_PICTURE;
        }

        if ($run->missingPictures > 0) {
            $looks[] = self::LOOK_MISSING;
        }

        return ['box' => $box, 'finish' => $finish, 'chunks' => $chunks, 'gaps' => $gaps, 'outcome' => $outcome, 'events' => $events, 'looks' => $looks];
    }

    /**
     * @param list<OnlineEntryMedia> $chunks
     *
     * @return list<array{fromMs: int, toMs: int}> the stretches of the solve nothing was filmed in
     */
    private function gaps(OnlineAdvanceRun $run, array $chunks, OnlineAdvanceOutcome $outcome): array
    {
        if ($run->startedAtMs === null || $run->endsAtMs === null) {
            return [];
        }

        $allowed = max(self::GAP_MS, 3 * self::frameEveryMs(intdiv($run->endsAtMs - $run->startedAtMs, 60_000)));
        $until = $outcome->finish->momentMs ?? $run->endsAtMs;
        $moments = [];

        foreach ($chunks as $chunk) {
            foreach ($chunk->manifest ?? [] as $frame) {
                $moments[] = (int) $frame['captureMs'];
            }
        }

        sort($moments);
        $gaps = [];
        $last = $run->startedAtMs;

        foreach ([...array_filter($moments, static fn (int $moment): bool => $moment > $run->startedAtMs && $moment < $until), $until] as $moment) {
            if ($moment - $last > $allowed) {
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
