<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Results\OnlineReviewCandidate;
use SpeedPuzzling\Web\Results\OnlineReviewFlag;
use SpeedPuzzling\Web\Results\OnlineReviewNote;
use SpeedPuzzling\Web\Results\OnlineReviewSuggestion;
use SpeedPuzzling\Web\Results\OnlineReviewTap;

/**
 * What the review reads from one participant's online entry (docs/features/online-competitions/README.md §5.9, §5.10,
 * §7) - pure, from the round's clock and the entry's events (GetOnlineReviewData). Everything counts for the round's
 * current run only - a run is one start of the round clock, its events are those from the start on; an earlier run's
 * (before a Reset) stay stored and listed, but never count:
 *
 * - **Taps**: every `finish.button`; one named by a `finish.button.undone` (`{eventId}`) is undone. A tap before the
 *   start (an earlier run's - Finished works only while a round runs) or after the end (the stop or the time limit,
 *   whichever came first) does not count.
 * - **Candidates** (Phase 2, OnlineReviewCandidate): every `finish.candidate` - raised hands the phone's detector held;
 *   one counts inside the round (a candidate has no undo), placed against the round like a tap.
 * - **Suggestion** (OnlineReviewSuggestion): in a round whose detection is `on`, the earliest of the first candidate that
 *   counts - and that the reviewer did not mark as a gap (stream RG) - and the first tap that counts (README §5.9: the official finish is the first candidate whose photo shows a
 *   complete puzzle - the reviewer looks at it and moves on with `G` when it shows a gap; stream P2F: a candidate after
 *   the participant's own tap is never suggested over the tap); otherwise - and in `shadow` / `off` always - the last
 *   tap that counts - the moment the participant's own page shows as their finish (compete_flow.js currentFinish()) -
 *   else the pieces reported at time-up, else none.
 * - **Status**: `confirmed` once a reviewer confirmed it; otherwise by the suggestion: `needs_look` (a finish to
 *   confirm), `unfinished` (pieces to confirm), `no_finish`.
 * - **Flags** (OnlineReviewFlag, README §7): a tap of the run that arrived LATE_ARRIVAL_MS or more after its moment
 *   while other things of the phone reached the server meanwhile (the heartbeats live only in the presence, so the
 *   phone's other events are the evidence that it was online - GetOnlineReviewData's `heard_meanwhile`); camera lost,
 *   page hidden and offline - how often and how long while the round ran (per device; a loss that began before the
 *   start counts from it once its return came in the run, a loss without its return lasts until the end when it began
 *   in the run; a page hidden comes back with the page reloaded - the new page is the one shown); the page reloaded
 *   (stream RP: `page.reloaded` - a page (re)opened while the round ran on a device that was ready) - how often in the
 *   run; more than one device in the run (the one holding the entry at the start - the last ready before it - and
 *   every device that sent anything since); more than one tap that counts; taps after the end; the start shown
 *   START_LATE_MS or more after GO; a tap later than its own arrival or measured on a clock that may be half a second
 *   off (start-precision.md); and whatever the entry
 *   stores itself.
 * - **Two devices** (venue.md §4) - `$pairedDevices` are the entry's devices paired with a code, from the server's record
 *   (OnlineEntryDevice), never from what an event claims; none = everything above exactly as before. They count as one
 *   device for the takeover flag; the camera moving between two of them is a calm **note** (OnlineReviewNote), no flag;
 *   camera lost, hidden, offline and reloads of one of them are left out only while another one held the camera
 *   (cameraHolders()). A camera round (`$cameraRound`) in which no device filmed is flagged `no_camera`.
 * - **Late** (OnlineLateReport, venue.md §4): in a round that confirms automatically (`$automatic`), the Done the
 *   automatic confirmation would take - or the pieces reported, without one - that reached the server more than
 *   OnlineAutoConfirmTiming::MAX_LATE_MS after its own moment: never confirmed by itself, a host decides.
 * - **No pictures around the finish** (OnlineFinishPictures, venue.md §4): in a camera round that confirms automatically, a
 *   Done without a picture of its own and without a periodic one at most 90 s before it is never confirmed by itself either
 *   (`picturesMissing`) - the camera died, with one device as with two. Flagged `no_finish_pictures` (its `seconds`: when in
 *   the round the last picture was taken, null: none in it) once the time its pictures needed has passed, until it is
 *   decided; pictures arriving later settle it (AutoConfirmOnlineFinish is queued again).
 * - **Adjustment**: a confirmed moment against the tap of the run nearest to it - confirmed − tap, the reviewer's
 *   correction (the accuracy report).
 * - **Detection** (Phase 2, the accuracy report - README §5.9): the detected candidate is the counting candidate
 *   nearest to the confirmed moment within MATCH_WINDOW_MS - before a confirmation the suggested one, else the one
 *   nearest to the reference tap, else the first; the **detection error** = confirmed − detected; the **delta** = the
 *   reference tap (the adjusted one, else the last tap that counts) − the counting candidate nearest to it within the
 *   window. With detection on (`shadow` / `on`): **missed raises** = counting taps without a counting candidate within
 *   the window, on a device whose detector watched the round then; **detector not running** (stream P2F) = such taps
 *   on a device whose detector did not (detectorRunningAt(): the device's latest `device.ready` - its `detector`, none
 *   on a page loaded while the detection was off - or `detector.changed` before the tap; unsupported, broken,
 *   skipped, a failed test, stopped as too slow) - not the detector's miss; **false raises** = counting candidates that
 *   are not the finish (the confirmed one; before a confirmation the suggested one), lie outside the window of every
 *   counting tap and - once confirmed - outside the window of the confirmed moment (a candidate that close is that
 *   finish's, wherever the reviewer moved the moment).
 * - **The reviewer's gap marks** (stream RG - the G key stored, OnlineReviewMomentVerdict; `gaps` = the event ids
 *   marked): a candidate the reviewer marked as a gap is **never a finish's candidate** - the photo at it showed an
 *   unfinished puzzle, the participant raised early; counting it as the finish's would put the seconds they still
 *   needed into the detector's error. So the mark overrides the window: it is never suggested (`on`), never the
 *   detected candidate, never the one of the detection error or the delta - the nearest unmarked counting candidate
 *   within the window is matched instead, and without one the finish has no detection (a tap-only finish: a missed
 *   raise on a device whose detector watched, else "detector not running"). A tap the reviewer marked as a gap keeps
 *   being matched against every counting candidate (its raise, if there was one, is usually marked too). **Premature
 *   raises** = every counting candidate marked as a gap; **false detections** = counting candidates not marked, neither
 *   the finish nor near a counting tap (nor, once confirmed, within the window of the confirmed moment) - the
 *   detector's own mistakes. `falseRaises` (the CSV's `false_raises`) = the false detections plus the premature raises
 *   without a tap near them. **Premature taps** = counting taps marked as a gap, but the one at the very moment the
 *   reviewer confirmed (a confirmation wins over a mark) - null without a counting tap; counted whatever the detection.
 *   Without marks nothing of this changes anything.
 *
 * @phpstan-import-type OnlineReviewEventRow from \SpeedPuzzling\Web\Query\GetOnlineReviewData
 */
final readonly class OnlineReviewAssessment
{
    public const int LATE_ARRIVAL_MS = 30_000;
    // The start shown this long after GO is worth a look (a phone that counted down shows it within a tenth of a second)
    public const int START_LATE_MS = 2_000;
    // A tap this much later than its arrival can not be right: more than a synced clock's error (clock_sync.js)
    public const int CLOCK_AHEAD_MS = 1_000;
    // The phone's clock is off by at most half the round trip it was measured with - from here half a second or more
    public const int CLOCK_UNSURE_RTT_MS = 1_000;
    // A tap and a candidate (or a confirmed moment and a candidate) this close are the same finish
    public const int MATCH_WINDOW_MS = 10_000;
    // The camera views the phone's detector reports (assets/online/hands_up_signal.js)
    public const array VIEWS = ['angled', 'topDown'];
    // How much of the late window does not count as "heard from" - an event sent in the same moment as the tap
    public const int HEARD_GRACE_MS = 5_000;

    public const string STATUS_NEEDS_LOOK = 'needs_look';
    public const string STATUS_CONFIRMED = 'confirmed';
    public const string STATUS_UNFINISHED = 'unfinished';
    public const string STATUS_NO_FINISH = 'no_finish';

    /**
     * @param list<OnlineReviewTap> $taps by moment
     * @param self::STATUS_* $status
     * @param list<OnlineReviewFlag> $flags
     * @param list<OnlineReviewCandidate> $candidates by moment
     */
    private function __construct(
        public array $taps,
        public OnlineReviewSuggestion $suggestion,
        public string $status,
        public array $flags,
        // The tap nearest to the confirmed moment, and confirmed − its moment
        public null|OnlineReviewTap $adjustedTap,
        public null|int $adjustmentMs,
        public array $candidates = [],
        // The tap the review stands on: the adjusted one, else the last tap that counts
        public null|OnlineReviewTap $referenceTap = null,
        // The candidate the finish was detected by, and confirmed − its moment (null before a confirmation)
        public null|OnlineReviewCandidate $detectedCandidate = null,
        public null|int $detectionErrorMs = null,
        // The reference tap − the counting candidate nearest to it within MATCH_WINDOW_MS
        public null|OnlineReviewCandidate $deltaCandidate = null,
        public null|int $deltaMs = null,
        // Null while the round's detection is off
        public null|int $missedRaises = null,
        public null|int $falseRaises = null,
        // Counting taps without a candidate on a device whose detector did not watch the round - null while it is off
        public null|int $detectorNotRunning = null,
        // The reviewer's gap marks (stream RG): the raises marked as a gap, the others that are neither the finish nor
        // near a tap - null while the detection is off -, and the taps marked as a gap (null without a counting tap)
        public null|int $prematureRaises = null,
        public null|int $falseDetections = null,
        public null|int $prematureTaps = null,
        // The finish rule as the participant's page and the automatic confirmation read it - "Keep puzzling" takes a finish
        // back (venue.md §4)
        public null|OnlineFinishRule $finishRule = null,
        // What the review mentions without a flag, by moment (the camera moved between two paired devices)
        /** @var list<OnlineReviewNote> */
        public array $notes = [],
        // The entry has devices paired with a code
        public bool $paired = false,
        /**
         * The Done the automatic confirmation takes, and the last tap of its finish: with paired devices the finish their
         * pages stand on - a device alone is exactly as before two devices, the tap the review suggests unless the
         * participant continued from it
         *
         * @var null|array{eventId: string, momentMs: int, lastMomentMs: int}
         */
        public null|array $automaticTap = null,
        // ... came too late to be confirmed by itself - null: in time, or the round does not confirm by itself
        public null|OnlineLateReport $late = null,
        // ... has no pictures around it in a camera round that confirms by itself - a host decides
        public bool $picturesMissing = false,
    ) {
    }

    /**
     * @param list<OnlineReviewEventRow> $events the entry's events (any order)
     * @param list<string> $storedFlags OnlineEntry::$flags
     * @param list<string> $gaps the event ids of the moments a reviewer marked as a gap (GetOnlineMomentVerdicts)
     * @param list<string> $pairedDevices the entry's devices paired with a code (the server's record, OnlineEntryDevice)
     * @param bool $cameraRound the round's participants film their puzzle
     * @param bool $automatic the round confirms results by itself (OnlineRound::confirmsAutomatically())
     */
    public static function of(
        RoundClock $clock,
        int $nowMs,
        bool $confirmed,
        null|int $confirmedMomentMs,
        null|string $reportedMeasure,
        null|int $reportedPieces,
        null|int $piecesTotal,
        array $events,
        array $storedFlags = [],
        OnlineDetectionMode $detection = OnlineDetectionMode::Off,
        array $gaps = [],
        array $pairedDevices = [],
        bool $cameraRound = false,
        bool $automatic = false,
    ): self {
        $marked = array_fill_keys(array_map(strtolower(...), $gaps), true);
        $isGap = static fn (string $eventId): bool => isset($marked[strtolower($eventId)]);
        usort($events, static fn (array $a, array $b): int => [$a['client_ms'], $a['id']] <=> [$b['client_ms'], $b['id']]);

        $taps = self::taps($clock, $events);
        $counting = array_values(array_filter($taps, static fn (OnlineReviewTap $tap): bool => $tap->counts()));
        // Which tap is the finish - of whichever device of the entry (OnlineFinishRule, venue.md §4): with one device its
        // last counting tap, as always; the review keeps a tap the participant continued from (it gives way to a later one)
        $inRound = array_values(array_filter($taps, static fn (OnlineReviewTap $tap): bool => $tap->position === OnlineReviewTap::IN_ROUND));
        $confirmedForRule = $confirmed ? $confirmedMomentMs : null;
        $reviewRule = OnlineFinishRule::of(array_map(self::finishTap(...), $inRound), keepPuzzlingTakesBack: false, confirmedMomentMs: $confirmedForRule);
        $pageRule = OnlineFinishRule::of(array_map(self::finishTap(...), $inRound), keepPuzzlingTakesBack: true, confirmedMomentMs: $confirmedForRule);
        $lastCounting = $reviewRule->finish === null ? null : self::tapById($taps, $reviewRule->finish->eventId);
        $candidates = self::candidates($clock, $events);
        $countingCandidates = array_values(array_filter($candidates, static fn (OnlineReviewCandidate $candidate): bool => $candidate->counts()));
        // The candidates that may be a finish's: never one the reviewer marked as a gap (stream RG) - without marks, all
        $finishCandidates = array_values(array_filter($countingCandidates, static fn (OnlineReviewCandidate $candidate): bool => $isGap($candidate->eventId) === false));
        $firstCandidate = $finishCandidates[0] ?? null;
        $firstCounting = $counting[0] ?? null;
        // A candidate after the participant's own tap never comes before the tap
        $tapFirst = $firstCounting !== null && $firstCandidate !== null && $firstCounting->momentMs < $firstCandidate->momentMs;

        // They said "not complete" and puzzle on: nothing to confirm yet - once the round is over, the tap they went on from
        // is better than nothing
        $stillPuzzling = ($clock->status === RoundClock::RUNNING || $clock->isInExtraTime())
            && $reviewRule->finish?->continued === true
            && $pageRule->finish === null
            && ($detection !== OnlineDetectionMode::On || $firstCandidate === null);

        if ($stillPuzzling) {
            $suggestion = OnlineReviewSuggestion::none();
        } elseif ($detection === OnlineDetectionMode::On && $firstCandidate !== null && $firstCandidate->seconds !== null && $tapFirst === false) {
            $suggestion = OnlineReviewSuggestion::detected($firstCandidate, $firstCandidate->seconds);
        } elseif ($detection === OnlineDetectionMode::On && $tapFirst && $firstCounting->seconds !== null) {
            $suggestion = OnlineReviewSuggestion::finished($firstCounting, $firstCounting->seconds);
        } elseif ($lastCounting !== null && $lastCounting->seconds !== null) {
            $suggestion = OnlineReviewSuggestion::finished($lastCounting, $lastCounting->seconds);
        } elseif ($reportedPieces !== null) {
            $suggestion = OnlineReviewSuggestion::unfinished(self::piecesPlaced($reportedMeasure, $reportedPieces, $piecesTotal), $reportedMeasure, $reportedPieces);
        } else {
            $suggestion = OnlineReviewSuggestion::none();
        }

        $status = match (true) {
            $confirmed => self::STATUS_CONFIRMED,
            $suggestion->kind === OnlineReviewSuggestion::FINISHED => self::STATUS_NEEDS_LOOK,
            $suggestion->kind === OnlineReviewSuggestion::UNFINISHED => self::STATUS_UNFINISHED,
            default => self::STATUS_NO_FINISH,
        };

        $adjustedTap = null;
        [$startMs] = self::window($clock);
        // The run's own taps - an earlier run's lie before its start
        $runTaps = $startMs === null ? [] : array_values(array_filter($taps, static fn (OnlineReviewTap $tap): bool => $tap->momentMs >= $startMs));

        if ($confirmedMomentMs !== null) {
            foreach ($runTaps as $tap) {
                if ($adjustedTap === null || abs($tap->momentMs - $confirmedMomentMs) < abs($adjustedTap->momentMs - $confirmedMomentMs)) {
                    $adjustedTap = $tap;
                }
            }
        }

        $referenceTap = $adjustedTap ?? $lastCounting;
        $confirmedMoment = $confirmed ? $confirmedMomentMs : null;
        $suggested = null;

        foreach ($finishCandidates as $candidate) {
            if ($candidate->eventId === $suggestion->candidateEventId) {
                $suggested = $candidate;
            }
        }

        $detectedCandidate = $confirmedMoment !== null
            ? self::nearestCandidate($finishCandidates, $confirmedMoment)
            : ($suggested ?? ($referenceTap === null ? null : self::nearestCandidate($finishCandidates, $referenceTap->momentMs)) ?? $firstCandidate);
        $deltaCandidate = $referenceTap === null ? null : self::nearestCandidate($finishCandidates, $referenceTap->momentMs);
        $missedRaises = null;
        $falseRaises = null;
        $detectorNotRunning = null;
        $prematureRaises = null;
        $falseDetections = null;

        if ($detection !== OnlineDetectionMode::Off) {
            $missedRaises = 0;
            $detectorNotRunning = 0;

            foreach ($counting as $tap) {
                // A finish is detected by an unmarked candidate only; a tap marked as a gap by any (its raise was seen)
                if (self::nearestCandidate($isGap($tap->eventId) ? $countingCandidates : $finishCandidates, $tap->momentMs) !== null) {
                    continue;
                }

                if (self::detectorRunningAt($events, $tap)) {
                    $missedRaises++;
                } else {
                    $detectorNotRunning++;
                }
            }

            // The finish: the confirmed one - before a confirmation the suggested one (never a marked one) is presumed it
            $finish = $confirmedMoment !== null ? $detectedCandidate : $suggested;
            $markedCandidates = array_values(array_filter($countingCandidates, static fn (OnlineReviewCandidate $candidate): bool => $isGap($candidate->eventId)));
            $withoutTap = static fn (OnlineReviewCandidate $candidate): bool => self::nearestTap($counting, $candidate->momentMs) === null;
            // Unmarked, not the finish, and - once confirmed - not near the confirmed moment (that close it is that finish's)
            $falseDetections = count(array_filter(
                $finishCandidates,
                static fn (OnlineReviewCandidate $candidate): bool => $candidate !== $finish
                    && $withoutTap($candidate)
                    && ($confirmedMoment === null || abs($candidate->momentMs - $confirmedMoment) > self::MATCH_WINDOW_MS),
            ));
            $prematureRaises = count($markedCandidates);
            $falseRaises = $falseDetections + count(array_filter($markedCandidates, $withoutTap));
        }

        // A tap marked as a gap - the participant tapped too early; the one the reviewer confirmed at its own moment is
        // the finish all the same
        $prematureTaps = $counting === [] ? null : count(array_filter(
            $counting,
            static fn (OnlineReviewTap $tap): bool => $isGap($tap->eventId) && $tap->momentMs !== $confirmedMoment,
        ));

        $paired = array_fill_keys($pairedDevices, true);
        $holders = self::cameraHolders($events, $paired);

        $automaticTap = self::automaticTap($suggestion, $pageRule, $paired !== []);
        $flags = self::flags($clock, $nowMs, $events, $runTaps, $storedFlags, $reviewRule, $taps, $paired, $holders, $cameraRound);
        $picturesMissing = $automatic && $cameraRound && $automaticTap !== null && self::picturesMissing($automaticTap, $pageRule, $events);

        if (
            $picturesMissing
            // Decided already - the pictures may be deleted by now
            && $confirmedForRule !== $automaticTap['momentMs']
            && self::picturesOverdue($automaticTap['eventId'], $taps, $nowMs)
            && array_any($flags, static fn (OnlineReviewFlag $flag): bool => $flag->code === OnlineReviewFlag::NO_CAMERA) === false
        ) {
            $flags[] = new OnlineReviewFlag(OnlineReviewFlag::NO_FINISH_PICTURES, seconds: self::lastPictureSeconds($automaticTap['eventId'], $events, $startMs));
        }

        return new self(
            taps: $taps,
            suggestion: $suggestion,
            status: $status,
            flags: $flags,
            adjustedTap: $adjustedTap,
            adjustmentMs: $adjustedTap === null ? null : $confirmedMomentMs - $adjustedTap->momentMs,
            candidates: $candidates,
            referenceTap: $referenceTap,
            detectedCandidate: $detectedCandidate,
            detectionErrorMs: $confirmedMoment === null || $detectedCandidate === null ? null : $confirmedMoment - $detectedCandidate->momentMs,
            deltaCandidate: $deltaCandidate,
            deltaMs: $referenceTap === null || $deltaCandidate === null ? null : $referenceTap->momentMs - $deltaCandidate->momentMs,
            missedRaises: $missedRaises,
            falseRaises: $falseRaises,
            detectorNotRunning: $detectorNotRunning,
            prematureRaises: $prematureRaises,
            falseDetections: $falseDetections,
            prematureTaps: $prematureTaps,
            finishRule: $pageRule,
            notes: self::cameraMoves($clock, $nowMs, $holders, $paired),
            paired: $paired !== [],
            automaticTap: $automaticTap,
            late: $automatic ? self::late($automaticTap, $suggestion, $taps, $events, $startMs, $reportedPieces) : null,
            picturesMissing: $picturesMissing,
        );
    }

    private static function finishTap(OnlineReviewTap $tap): OnlineFinishTap
    {
        return new OnlineFinishTap($tap->eventId, $tap->deviceId, $tap->momentMs, $tap->receivedAtMs, $tap->undone, $tap->continued, $tap->takenBackAtMs);
    }

    /**
     * @param list<OnlineReviewTap> $taps
     */
    private static function tapById(array $taps, string $eventId): null|OnlineReviewTap
    {
        foreach ($taps as $tap) {
            if (strtolower($tap->eventId) === strtolower($eventId)) {
                return $tap;
            }
        }

        return null;
    }

    /**
     * Did the tap's phone have its finish detector watching the round then? Its own reports up to the tap decide - the
     * latest of its `device.ready` (the `detector` it was ready with: ready and a set-up test neither failed nor
     * skipped; none at all = a page loaded while the round's detection was off) and its `detector.changed` (`running`,
     * stream P2F). No report: not running.
     *
     * @param list<OnlineReviewEventRow> $events by moment
     */
    private static function detectorRunningAt(array $events, OnlineReviewTap $tap): bool
    {
        $running = false;

        foreach ($events as $event) {
            if ($event['client_ms'] > $tap->momentMs) {
                break;
            }

            if ($event['device_id'] !== $tap->deviceId) {
                continue;
            }

            if ($event['type'] === OnlineEventType::DeviceReady->value) {
                $detector = $event['payload']['detector'] ?? null;
                $running = is_array($detector)
                    && ($detector['state'] ?? null) === 'ready'
                    && in_array($detector['setupTest'] ?? null, ['failed', 'skipped'], true) === false;
            } elseif ($event['type'] === OnlineEventType::DetectorChanged->value) {
                $running = ($event['payload']['running'] ?? null) === true;
            }
        }

        return $running;
    }

    /**
     * Of the candidates, the one nearest to a moment within MATCH_WINDOW_MS - the earlier one on a tie
     *
     * @param list<OnlineReviewCandidate> $candidates by moment
     */
    private static function nearestCandidate(array $candidates, int $momentMs): null|OnlineReviewCandidate
    {
        $nearest = null;

        foreach ($candidates as $candidate) {
            $distance = abs($candidate->momentMs - $momentMs);

            if ($distance <= self::MATCH_WINDOW_MS && ($nearest === null || $distance < abs($nearest->momentMs - $momentMs))) {
                $nearest = $candidate;
            }
        }

        return $nearest;
    }

    /**
     * Of the taps, the one nearest to a moment within MATCH_WINDOW_MS
     *
     * @param list<OnlineReviewTap> $taps
     */
    private static function nearestTap(array $taps, int $momentMs): null|OnlineReviewTap
    {
        $nearest = null;

        foreach ($taps as $tap) {
            $distance = abs($tap->momentMs - $momentMs);

            if ($distance <= self::MATCH_WINDOW_MS && ($nearest === null || $distance < abs($nearest->momentMs - $momentMs))) {
                $nearest = $tap;
            }
        }

        return $nearest;
    }

    /**
     * Pieces placed from a time-up report: as reported in "placed", the puzzle's pieces minus the report in "left" -
     * null when the measure or the piece count is not known
     */
    public static function piecesPlaced(null|string $measure, int $pieces, null|int $piecesTotal): null|int
    {
        return match ($measure) {
            OnlineUnfinishedMeasure::PiecesPlaced->value => $pieces,
            OnlineUnfinishedMeasure::PiecesLeft->value => $piecesTotal === null ? null : max(0, $piecesTotal - $pieces),
            default => null,
        };
    }

    /**
     * The end is the end of the extra time on a clock that has one (docs/features/online-competitions/extra-time.md): a
     * Finished tap in the extra time counts, one after it is `after_end` - while the extra time runs nothing lies after it
     *
     * @return array{0: null|int, 1: null|int} the moments a moment must lie between to count: the start, and the end
     *                                         once the round ended (null while it runs - nothing can lie after now)
     */
    public static function window(RoundClock $clock): array
    {
        if ($clock->startedAtMs === null || $clock->status === RoundClock::WAITING || $clock->status === RoundClock::SCHEDULED) {
            return [null, null];
        }

        return [$clock->startedAtMs, $clock->isOverForEverybody() ? $clock->finalEndsAtMs() : null];
    }

    /**
     * The finish candidates with what the phone's detector said about each (the `finish.candidate` payload - any value
     * of the wrong type or outside its set is left out)
     *
     * @param list<OnlineReviewEventRow> $events by moment
     * @return list<OnlineReviewCandidate>
     */
    private static function candidates(RoundClock $clock, array $events): array
    {
        [$startMs, $endMs] = self::window($clock);
        $candidates = [];

        foreach ($events as $event) {
            if ($event['type'] !== OnlineEventType::FinishCandidate->value) {
                continue;
            }

            $momentMs = $event['client_ms'];
            $position = match (true) {
                $startMs === null || $momentMs < $startMs => OnlineReviewTap::BEFORE_START,
                $endMs !== null && $momentMs > $endMs => OnlineReviewTap::AFTER_END,
                default => OnlineReviewTap::IN_ROUND,
            };
            $payload = $event['payload'];
            $score = $payload['score'] ?? null;
            $view = $payload['view'] ?? null;
            $mode = $payload['mode'] ?? null;

            $candidates[] = new OnlineReviewCandidate(
                eventId: $event['id'],
                momentMs: $momentMs,
                receivedAtMs: $event['received_at_ms'],
                deviceId: $event['device_id'],
                position: $position,
                lateMs: max(0, $event['received_at_ms'] - $momentMs),
                heardMeanwhile: $event['heard_meanwhile'],
                seconds: $position === OnlineReviewTap::IN_ROUND ? intdiv($momentMs - $startMs, 1000) : null,
                detectedAtMs: self::integer($payload['detectedAtMs'] ?? null),
                heldMs: self::integer($payload['heldMs'] ?? null),
                score: (is_int($score) || is_float($score)) && is_finite((float) $score) ? round((float) $score, 3) : null,
                view: is_string($view) && in_array($view, self::VIEWS, true) ? $view : null,
                mode: is_string($mode) && OnlineDetectionMode::tryFrom($mode) !== null ? $mode : null,
                machineVersion: self::integer($payload['machineVersion'] ?? null),
            );
        }

        return $candidates;
    }

    /**
     * A whole number of the payload - JSON may carry one as `12.0`, a moment may come with a fraction
     */
    private static function integer(mixed $value): null|int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_float($value) && is_finite($value) && abs($value) < 2 ** 53 ? (int) round($value) : null;
    }

    /**
     * @param list<OnlineReviewEventRow> $events by moment
     * @return list<OnlineReviewTap>
     */
    private static function taps(RoundClock $clock, array $events): array
    {
        [$startMs, $endMs] = self::window($clock);
        $undone = [];
        $continued = [];
        $takenBackAt = [];

        foreach ($events as $event) {
            $tapId = $event['payload']['eventId'] ?? null;

            if (!is_string($tapId)) {
                continue;
            }

            $tapId = strtolower($tapId);

            if ($event['type'] === OnlineEventType::FinishButtonUndone->value) {
                $undone[$tapId] = true;
            } elseif ($event['type'] === OnlineEventType::FinishButtonContinued->value) {
                $continued[$tapId] = true;
            } else {
                continue;
            }

            $takenBackAt[$tapId] = min($takenBackAt[$tapId] ?? PHP_INT_MAX, $event['client_ms']);
        }

        $taps = [];

        foreach ($events as $event) {
            if ($event['type'] !== OnlineEventType::FinishButton->value) {
                continue;
            }

            $momentMs = $event['client_ms'];
            $position = match (true) {
                $startMs === null || $momentMs < $startMs => OnlineReviewTap::BEFORE_START,
                $endMs !== null && $momentMs > $endMs => OnlineReviewTap::AFTER_END,
                default => OnlineReviewTap::IN_ROUND,
            };

            $taps[] = new OnlineReviewTap(
                eventId: $event['id'],
                momentMs: $momentMs,
                receivedAtMs: $event['received_at_ms'],
                deviceId: $event['device_id'],
                undone: isset($undone[strtolower($event['id'])]),
                position: $position,
                lateMs: max(0, $event['received_at_ms'] - $momentMs),
                heardMeanwhile: $event['heard_meanwhile'],
                seconds: $position === OnlineReviewTap::IN_ROUND ? intdiv($momentMs - $startMs, 1000) : null,
                continued: isset($continued[strtolower($event['id'])]),
                takenBackAtMs: $takenBackAt[strtolower($event['id'])] ?? null,
            );
        }

        return $taps;
    }

    /**
     * @param list<OnlineReviewEventRow> $events by moment
     * @param list<OnlineReviewTap> $taps the run's own (from its start on)
     * @param list<string> $storedFlags
     * @param list<OnlineReviewTap> $allTaps every tap, by moment
     * @param array<array-key, true> $paired the devices paired with a code
     * @param list<array{atMs: int, deviceId: null|string}> $holders cameraHolders()
     * @return list<OnlineReviewFlag>
     */
    private static function flags(RoundClock $clock, int $nowMs, array $events, array $taps, array $storedFlags, OnlineFinishRule $rule, array $allTaps, array $paired, array $holders, bool $cameraRound): array
    {
        $flags = [];
        // Two devices (venue.md §4): only the absence of the one that films matters to the evidence
        $evidenceEvents = self::evidenceEvents($events, $paired, $holders);

        $late = array_filter(
            $taps,
            static fn (OnlineReviewTap $tap): bool => $tap->undone === false && $tap->heardMeanwhile && $tap->lateMs >= self::LATE_ARRIVAL_MS,
        );

        if ($late !== []) {
            $flags[] = new OnlineReviewFlag(
                OnlineReviewFlag::ARRIVED_LATE,
                count: count($late),
                seconds: intdiv(max(array_map(static fn (OnlineReviewTap $tap): int => $tap->lateMs, $late)), 1000),
            );
        }

        $ahead = array_filter($taps, static fn (OnlineReviewTap $tap): bool => $tap->undone === false && self::isClockAhead($tap->momentMs, $tap->receivedAtMs));

        if ($ahead !== []) {
            $aheadMs = max(array_map(self::aheadMs(...), $ahead));
            $flags[] = new OnlineReviewFlag(OnlineReviewFlag::CLOCK_AHEAD, seconds: intdiv($aheadMs, 1000));
        }

        $unsureMs = self::clockErrorMs($events, $taps);

        if (self::tapOnClockNeverSynced($events, $taps)) {
            $flags[] = new OnlineReviewFlag(OnlineReviewFlag::CLOCK_UNSURE);
        } elseif ($unsureMs !== null) {
            $flags[] = new OnlineReviewFlag(OnlineReviewFlag::CLOCK_UNSURE, seconds: (int) ceil($unsureMs / 1000));
        }

        [$startMs, $endMs] = self::window($clock);

        if ($startMs !== null) {
            $startLateMs = self::startLateMs($events, $startMs);

            if ($startLateMs !== null && $startLateMs >= self::START_LATE_MS) {
                $flags[] = new OnlineReviewFlag(OnlineReviewFlag::START_LATE, seconds: intdiv($startLateMs, 1000));
            }

            $until = $endMs ?? max($startMs, $nowMs);
            $outages = [
                OnlineReviewFlag::CAMERA_LOST => [OnlineEventType::CameraLost, [OnlineEventType::CameraBack]],
                // The old page went hidden as it was reloaded - the new one is shown: the reload is the return
                OnlineReviewFlag::PAGE_HIDDEN => [OnlineEventType::PageHidden, [OnlineEventType::PageVisible, OnlineEventType::PageReloaded]],
                OnlineReviewFlag::OFFLINE => [OnlineEventType::NetworkOffline, [OnlineEventType::NetworkOnline]],
            ];

            foreach ($outages as $code => [$down, $ups]) {
                $outage = self::outage($evidenceEvents, $down, $ups, $startMs, $until);

                if ($outage !== null) {
                    $flags[] = new OnlineReviewFlag($code, count: $outage[0], seconds: intdiv($outage[1], 1000));
                }
            }

            $reloads = count(array_filter(
                $evidenceEvents,
                static fn (array $event): bool => $event['type'] === OnlineEventType::PageReloaded->value
                    && $event['client_ms'] >= $startMs
                    && $event['client_ms'] <= $until,
            ));

            if ($reloads > 0) {
                $flags[] = new OnlineReviewFlag(OnlineReviewFlag::PAGE_RELOADED, count: $reloads);
            }
        }

        $devices = $startMs === null ? [] : self::devicesOfTheRun($events, $startMs);
        // The devices paired with a code are one - any other device is a takeover, whatever it says about itself
        $unpaired = array_filter($devices, static fn (string $device): bool => !isset($paired[$device]));
        $deviceCount = count($unpaired) + (count($unpaired) < count($devices) ? 1 : 0);

        if ($deviceCount > 1) {
            $flags[] = new OnlineReviewFlag(OnlineReviewFlag::TAKEOVER, count: $deviceCount);
        }

        if ($cameraRound && $startMs !== null && self::filmedByNobody($events, $startMs, $rule->finish->momentMs ?? $endMs ?? max($startMs, $nowMs))) {
            $flags[] = new OnlineReviewFlag(OnlineReviewFlag::NO_CAMERA);
        }

        // Taps of two devices within the undo window are one finish (OnlineFinishRule) - with one device, every counting tap
        if ($rule->countingFinishes > 1) {
            $flags[] = new OnlineReviewFlag(OnlineReviewFlag::SEVERAL_TAPS, count: $rule->countingFinishes);
        }

        // A tap of another device that is earlier than the finish and did not move it (one that arrived late, or after a
        // result was confirmed) - the host decides (venue.md §4)
        if ($rule->finish !== null && $rule->earlierElsewhere !== []) {
            $earlierBy = 0;

            foreach ($rule->earlierElsewhere as $eventId) {
                $tap = self::tapById($allTaps, $eventId);
                $earlierBy = max($earlierBy, $tap === null ? 0 : $rule->finish->momentMs - $tap->momentMs);
            }

            $flags[] = new OnlineReviewFlag(OnlineReviewFlag::EARLIER_TAP_ELSEWHERE, count: count($rule->earlierElsewhere), seconds: intdiv($earlierBy, 1000));
        }

        $afterEnd = count(array_filter($taps, static fn (OnlineReviewTap $tap): bool => $tap->undone === false && $tap->position === OnlineReviewTap::AFTER_END));

        if ($afterEnd > 0) {
            $flags[] = new OnlineReviewFlag(OnlineReviewFlag::TAP_AFTER_END, count: $afterEnd);
        }

        $codes = array_map(static fn (OnlineReviewFlag $flag): string => $flag->code, $flags);

        foreach ($storedFlags as $stored) {
            if (in_array($stored, $codes, true) === false) {
                $flags[] = new OnlineReviewFlag($stored);
                $codes[] = $stored;
            }
        }

        return $flags;
    }

    /**
     * How much later than its arrival a tap says it happened - positive only when the phone's clock was wrong. Such a tap
     * is never confirmed automatically (OnlineAutoConfirmation).
     */
    private static function aheadMs(OnlineReviewTap $tap): int
    {
        return $tap->momentMs - $tap->receivedAtMs;
    }

    /**
     * A tap that says it happened CLOCK_AHEAD_MS or more after it reached the server: the phone's clock was wrong - the flag
     * `clock_ahead`, never recorded by itself (OnlineAutoConfirmation), and the live board's "waiting for the host"
     * (OnlineWaitsForHost) - one rule
     */
    public static function isClockAhead(int $momentMs, int $receivedAtMs): bool
    {
        return $momentMs - $receivedAtMs >= self::CLOCK_AHEAD_MS;
    }

    /**
     * A tap not undone carries no clock measure (`rtt_ms` null: its page never had an answer of the clock's sync) on a
     * device that said, getting ready by itself, that its clock was not synced (`auto` with `clock.rttMs` null -
     * ready-step.md: after AUTO_READY_CLOCK_WAIT_MS the page goes on without the sync). How far off that clock is nobody
     * knows: `clock_unsure` without seconds, never confirmed automatically. A tap without a measure of a page of before
     * (or one that tapped "I'm ready") stays as it was.
     *
     * @param list<OnlineReviewEventRow> $events by moment
     * @param list<OnlineReviewTap> $taps
     */
    private static function tapOnClockNeverSynced(array $events, array $taps): bool
    {
        $tapIds = [];

        foreach ($taps as $tap) {
            if ($tap->undone === false) {
                $tapIds[$tap->eventId] = true;
            }
        }

        if ($tapIds === []) {
            return false;
        }

        $unsynced = [];

        foreach ($events as $event) {
            $clock = $event['payload']['clock'] ?? null;

            if (
                $event['type'] === OnlineEventType::DeviceReady->value
                && ($event['payload']['auto'] ?? false) === true
                && is_array($clock)
                && array_key_exists('rttMs', $clock)
                && $clock['rttMs'] === null
            ) {
                $unsynced[$event['device_id']] = true;
            }
        }

        foreach ($events as $event) {
            if (isset($tapIds[$event['id']], $unsynced[$event['device_id']]) && $event['rtt_ms'] === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The largest clock error of the taps not undone - null when every one was measured well enough (or says nothing)
     *
     * @param list<OnlineReviewEventRow> $events by moment
     * @param list<OnlineReviewTap> $taps
     */
    private static function clockErrorMs(array $events, array $taps): null|float
    {
        $tapIds = [];

        foreach ($taps as $tap) {
            if ($tap->undone === false) {
                $tapIds[$tap->eventId] = true;
            }
        }

        $worst = null;

        foreach ($events as $event) {
            if (isset($tapIds[$event['id']]) && $event['rtt_ms'] !== null && $event['rtt_ms'] >= self::CLOCK_UNSURE_RTT_MS) {
                $worst = max($worst ?? 0.0, $event['rtt_ms'] / 2);
            }
        }

        return $worst;
    }

    /**
     * How long after GO the participant's first page showed this run's start (`start.seen`) - null when none said so
     *
     * @param list<OnlineReviewEventRow> $events by moment
     */
    private static function startLateMs(array $events, int $startMs): null|int
    {
        $least = null;

        foreach ($events as $event) {
            if ($event['type'] !== OnlineEventType::StartSeen->value || self::integer($event['payload']['startedAtMs'] ?? null) !== $startMs) {
                continue;
            }

            $lateMs = self::integer($event['payload']['lateMs'] ?? null);

            if ($lateMs !== null && ($least === null || $lateMs < $least)) {
                $least = $lateMs;
            }
        }

        return $least;
    }

    /**
     * The one rule of "Keep puzzling" after a result was recorded by itself (venue.md §4): the official result is still
     * exactly what the automatic confirmation wrote, and its puzzler took back the finish it stands on. Such a result is
     * withdrawn (OnlineAutoConfirmation) - from then on the entry is one without a decision on every page.
     *
     * @param null|int $automaticMomentMs the Done confirmed by itself - null: not confirmed, by a person, or pieces
     * @param list<int> $takenBackMomentsMs OnlineFinishRule::$takenBackMomentsMs
     */
    public static function automaticResultTakenBack(RoundEntryResult $official, null|int $automaticMomentMs, array $takenBackMomentsMs, int $startedAtMs): bool
    {
        return $automaticMomentMs !== null
            && in_array($automaticMomentMs, $takenBackMomentsMs, true)
            && $official->equals(RoundEntryResult::finished(intdiv($automaticMomentMs - $startedAtMs, 1000)));
    }

    /**
     * A finish (or the pieces) without an official result that nothing records by itself any more (venue.md §4) - a host
     * removed it: it was confirmed (by itself or in the review) and is not official now, or a result a person took back
     * was the last word of published results. The puzzler's page and the live board say that there is none. Not one whose
     * automatic confirmation is still to come - that one is pending -, nor a finish after the removal
     * (isFinishAfterRemoval()).
     *
     * @param bool $confirmed the online entry's review status is Confirmed
     * @param null|int $finishedMs the finish that stands, or the round's end for reported pieces - null: neither
     */
    public static function isWithoutResult(RoundEntryResult $official, bool $confirmed, bool $resultsPublished, bool $enteredByPerson, null|DateTimeImmutable $enteredAt, null|int $finishedMs): bool
    {
        return $official->isNone()
            && ($confirmed || ($finishedMs !== null && self::isRemovedFromPublished($resultsPublished, $enteredByPerson, $enteredAt, $finishedMs)));
    }

    /**
     * Published results without a result a person removed after the finish happened - final (venue.md §4). A finish made
     * after the removal (a host typed into the wrong row while they still solved) and one no person touched are recorded
     * as ever: the host may publish within the seconds between a Done and its confirmation.
     */
    public static function isRemovedFromPublished(bool $resultsPublished, bool $enteredByPerson, null|DateTimeImmutable $enteredAt, int $finishedMs): bool
    {
        // Stored in whole seconds
        return $resultsPublished && $enteredByPerson && $enteredAt !== null && RoundClock::milliseconds($enteredAt) + 1000 > $finishedMs;
    }

    /**
     * A finish (or the pieces) that reached the server after a host removed the confirmed result (venue.md §4): nobody has
     * seen it. Not recorded by itself - the host's word stays -, it waits for a host as any late one does, until somebody
     * confirms it or types and removes a result again. Not once the results are published without it: those are final.
     *
     * @param bool $confirmed the online entry's review status is Confirmed - of the finish before
     * @param null|int $finishedMs the finish that stands, or the round's end for reported pieces - null: neither
     * @param null|int $receivedMs its arrival (arrivalOf())
     */
    public static function isFinishAfterRemoval(RoundEntryResult $official, bool $confirmed, bool $resultsPublished, bool $enteredByPerson, null|DateTimeImmutable $enteredAt, null|int $finishedMs, null|int $receivedMs): bool
    {
        return $confirmed
            && $official->isNone()
            && $enteredByPerson
            && $enteredAt !== null
            && $finishedMs !== null
            && $receivedMs !== null
            // Stored in whole seconds
            && $receivedMs >= RoundClock::milliseconds($enteredAt) + 1000
            && self::isRemovedFromPublished($resultsPublished, $enteredByPerson, $enteredAt, $finishedMs) === false;
    }

    /**
     * When the finish that stands reached the server - without one, the pieces reported last
     *
     * @param list<array{id: string, type: string, client_ms: int, received_at_ms: int, ...}> $events
     */
    public static function arrivalOf(OnlineFinishRule $rule, array $events): null|int
    {
        $receivedMs = null;
        $reportedMs = null;

        foreach ($events as $event) {
            if ($rule->finish !== null) {
                if (strtolower($event['id']) === strtolower($rule->finish->eventId)) {
                    return $event['received_at_ms'];
                }
            } elseif ($event['type'] === OnlineEventType::TimeUpPieces->value && ($reportedMs === null || $event['client_ms'] >= $reportedMs)) {
                $reportedMs = $event['client_ms'];
                $receivedMs = $event['received_at_ms'];
            }
        }

        return $receivedMs;
    }

    /**
     * The other half of that rule (venue.md §4): the official result is a person's - confirmed in the review, typed at the
     * desk (typed back too), completed there (missing pieces, solved puzzles), marked qualified, or the round's results are
     * published. Not what the automatic confirmation wrote and nobody touched since. Such a result is final: no tap reopens
     * it (OnlineAutoConfirmation), and the puzzler's page shows it as the organiser's (OnlineRoundState
     * `entry.decidedByPerson`) - with no "Keep puzzling".
     *
     * @param bool $recordedAutomatically the online entry was confirmed by itself (OnlineEntry::$autoConfirmedAt)
     */
    public static function decidedByPerson(CompetitionParticipantRound|CompetitionTeam $officialEntry, bool $recordedAutomatically): bool
    {
        if ($officialEntry->officialResult()->isNone()) {
            return false;
        }

        if ($officialEntry->isQualified() || $officialEntry->round->areResultsPublished()) {
            return true;
        }

        return !($recordedAutomatically
            && $officialEntry->resultEnteredBy === null
            && $officialEntry->resultMissingPieces === null
            && $officialEntry->resultPuzzles === null);
    }

    /**
     * @return null|array{eventId: string, momentMs: int, lastMomentMs: int}
     */
    private static function automaticTap(OnlineReviewSuggestion $suggestion, OnlineFinishRule $pageRule, bool $paired): null|array
    {
        $finish = $pageRule->finish;

        if ($paired) {
            // Not complete at a later moment than this finish of the other device: a person decides
            return $finish === null || array_any($pageRule->continuedMomentsMs, static fn (int $momentMs): bool => $momentMs > $finish->momentMs) ? null : ['eventId' => $finish->eventId, 'momentMs' => $finish->momentMs, 'lastMomentMs' => $finish->lastMomentMs];
        }

        if (
            $suggestion->kind !== OnlineReviewSuggestion::FINISHED
            || $suggestion->source !== OnlineReviewSuggestion::SOURCE_BUTTON
            || $suggestion->momentMs === null
            || $suggestion->tapEventId === null
            || in_array($suggestion->momentMs, $pageRule->continuedMomentsMs, true)
        ) {
            return null;
        }

        return [
            'eventId' => $suggestion->tapEventId,
            'momentMs' => $suggestion->momentMs,
            'lastMomentMs' => $finish?->momentMs === $suggestion->momentMs ? $finish->lastMomentMs : $suggestion->momentMs,
        ];
    }

    /**
     * @param null|array{eventId: string, momentMs: int, lastMomentMs: int} $automaticTap
     * @param list<OnlineReviewTap> $taps
     * @param list<OnlineReviewEventRow> $events
     */
    private static function late(null|array $automaticTap, OnlineReviewSuggestion $suggestion, array $taps, array $events, null|int $startMs, null|int $reportedPieces): null|OnlineLateReport
    {
        // A detected raise of hands is never confirmed by itself anyway
        if ($startMs === null || $suggestion->source === OnlineReviewSuggestion::SOURCE_DETECTION) {
            return null;
        }

        if ($automaticTap !== null) {
            // The tap whose moment counts - a tap of the other device that came in time proves nothing about it
            $tap = self::tapById($taps, $automaticTap['eventId']);

            return $tap === null ? null : OnlineLateReport::of(OnlineLateReport::DONE, $tap->eventId, $tap->momentMs, $tap->receivedAtMs);
        }

        return $reportedPieces === null ? null : OnlineLateReport::ofPiecesOrStop($events, $startMs);
    }

    /**
     * None of the finish's taps (of whichever device) has a picture of its own, and no periodic one is recent enough
     *
     * @param array{eventId: string, momentMs: int, lastMomentMs: int} $automaticTap
     * @param list<OnlineReviewEventRow> $events
     */
    private static function picturesMissing(array $automaticTap, OnlineFinishRule $pageRule, array $events): bool
    {
        $finish = $pageRule->finish;
        $tapIds = $finish !== null && in_array(strtolower($automaticTap['eventId']), array_map(strtolower(...), $finish->tapIds), true)
            ? array_map(strtolower(...), $finish->tapIds)
            : [strtolower($automaticTap['eventId'])];
        $known = false;

        foreach ($events as $event) {
            $pictures = $event['pictures'] ?? null;

            if ($pictures === null || !in_array(strtolower($event['id']), $tapIds, true)) {
                continue;
            }

            $known = true;

            if ($pictures->areEnough($automaticTap['momentMs'])) {
                return false;
            }
        }

        return $known;
    }

    /**
     * The automatic confirmation had its turn: the pictures of a Done had the time to arrive
     *
     * @param list<OnlineReviewTap> $taps
     */
    private static function picturesOverdue(string $eventId, array $taps, int $nowMs): bool
    {
        $tap = self::tapById($taps, $eventId);

        return $tap !== null && $tap->receivedAtMs + OnlineAutoConfirmTiming::DELAY_MS <= $nowMs;
    }

    /**
     * When in the round the last picture before the Done was taken - null: none in this run
     *
     * @param list<OnlineReviewEventRow> $events
     */
    private static function lastPictureSeconds(string $eventId, array $events, null|int $startMs): null|int
    {
        foreach ($events as $event) {
            $lastMs = ($event['pictures'] ?? null)?->lastPeriodicMs;

            if ($event['id'] === $eventId && $lastMs !== null && $startMs !== null && $lastMs >= $startMs) {
                return intdiv($lastMs - $startMs, 1000);
            }
        }

        return null;
    }

    /**
     * Who filmed, in order: the moments the camera holder changed and the device that held it from then on (null: the
     * holder gave it up and nobody took it yet) - read as RecordOnlineEntryEventsHandler decides OnlineEntry::$activeDeviceId:
     * every `device.ready` takes the camera, but that of a device paired with a code that says it is only the Done button
     *
     * @param list<OnlineReviewEventRow> $events by moment
     * @param array<array-key, true> $paired
     * @return list<array{atMs: int, deviceId: null|string}>
     */
    private static function cameraHolders(array $events, array $paired): array
    {
        $holders = [];
        $holder = null;

        foreach ($events as $event) {
            if ($event['type'] !== OnlineEventType::DeviceReady->value) {
                continue;
            }

            $next = $event['device_id'];

            if (isset($paired[$event['device_id']]) && self::saysNoCamera($event)) {
                $next = $holder === $event['device_id'] ? null : $holder;
            }

            if ($next !== $holder) {
                $holders[] = ['atMs' => $event['client_ms'], 'deviceId' => $next];
                $holder = $next;
            }
        }

        return $holders;
    }

    /**
     * The camera moved from one device of a pairing to another one while the round ran - each time
     *
     * @param list<array{atMs: int, deviceId: null|string}> $holders cameraHolders()
     * @param array<array-key, true> $paired
     * @return list<OnlineReviewNote>
     */
    private static function cameraMoves(RoundClock $clock, int $nowMs, array $holders, array $paired): array
    {
        [$startMs, $endMs] = self::window($clock);

        if ($startMs === null || $paired === []) {
            return [];
        }

        $untilMs = $endMs ?? max($startMs, $nowMs);
        $notes = [];
        $last = null;

        foreach ($holders as ['atMs' => $atMs, 'deviceId' => $deviceId]) {
            if ($deviceId === null) {
                continue;
            }

            if ($last !== null && $last !== $deviceId && isset($paired[$last], $paired[$deviceId]) && $atMs >= $startMs && $atMs <= $untilMs) {
                $notes[] = new OnlineReviewNote(OnlineReviewNote::CAMERA_MOVED, $atMs);
            }

            $last = $deviceId;
        }

        return $notes;
    }

    /**
     * The events the evidence flags (camera lost, hidden, offline, reloaded) read: without those a paired device sent
     * while another paired device held the camera. A device the camera moved away from is back from whatever it was
     * gone for at that moment - the other one films from there on.
     *
     * @param list<OnlineReviewEventRow> $events by moment
     * @param array<array-key, true> $paired
     * @param list<array{atMs: int, deviceId: null|string}> $holders cameraHolders()
     * @return list<OnlineReviewEventRow> by moment
     */
    private static function evidenceEvents(array $events, array $paired, array $holders): array
    {
        if ($paired === []) {
            return $events;
        }

        $kept = [];
        $holder = null;
        $next = 0;

        foreach ($events as $event) {
            while ($next < count($holders) && $holders[$next]['atMs'] <= $event['client_ms']) {
                $holder = $holders[$next]['deviceId'];

                if ($holder !== null && isset($paired[$holder])) {
                    foreach (array_keys($paired) as $device) {
                        if ((string) $device !== $holder) {
                            foreach ([OnlineEventType::CameraBack, OnlineEventType::PageVisible, OnlineEventType::NetworkOnline] as $return) {
                                $kept[] = [...$event, 'type' => $return->value, 'device_id' => (string) $device, 'client_ms' => $holders[$next]['atMs'], 'payload' => []];
                            }
                        }
                    }
                }

                $next++;
            }

            $elsewhere = $holder !== null && $holder !== $event['device_id'] && isset($paired[$holder], $paired[$event['device_id']]);

            if ($elsewhere === false) {
                $kept[] = $event;
            }
        }

        return $kept;
    }

    /**
     * Nobody filmed between two moments of a camera round: devices were ready, and every one that was ready then said it
     * had no camera. Here a device's own word is believed whether it was paired or not - it says it did not film. A ready
     * that says its camera was not on counts as one that does not film (readyWithoutCamera()).
     *
     * @param list<OnlineReviewEventRow> $events by moment
     */
    private static function filmedByNobody(array $events, int $fromMs, int $untilMs): bool
    {
        $holder = null;
        $filmed = false;
        $ready = false;
        $readies = array_filter($events, static fn (array $event): bool => $event['type'] === OnlineEventType::DeviceReady->value && $event['client_ms'] <= $untilMs);
        // A ready the server kept from the entry (OnlineAutoReadyRule: another device held it) never filmed for it - its
        // camera being on must not hide that the one holding the entry had none
        $refused = self::replayReadies($readies, $fromMs)['refused'];

        foreach ($events as $index => $event) {
            if ($event['type'] !== OnlineEventType::DeviceReady->value || $event['client_ms'] > $untilMs || isset($refused[$index])) {
                continue;
            }

            $ready = true;

            if ($event['client_ms'] > $fromMs && $holder !== null) {
                $filmed = true;
            }

            if (self::saysNoCamera($event) === false && self::readyWithoutCamera($event) === false) {
                $holder = $event['device_id'];
            } elseif ($holder === $event['device_id']) {
                $holder = null;
            }
        }

        return $ready && $filmed === false && $holder === null;
    }

    /**
     * @param OnlineReviewEventRow $event a `device.ready`
     */
    private static function saysNoCamera(array $event): bool
    {
        $roles = $event['payload']['roles'] ?? null;

        return is_array($roles) && ($roles['camera'] ?? null) === false;
    }

    /**
     * A ready that says its camera was not on (`camera.ok` false), whoever sent it: a page ready by itself at the start
     * (`auto`, ready-step.md), the same page telling its roles again later ("Use as the Done button", the sound, a mode
     * change), "Use this device instead" whose camera did not open. In a camera round it does not film - a host checks
     * what was filmed (Jan, 2026-12-21: the result waits for the host's check, it must never confirm by itself). The page
     * says it, so it is a sign for a host, not a proof. Read for `no_camera` only - a simple timer has no camera; a device
     * of a pairing that is only the Done button says so by its roles (saysNoCamera()). A ready of before without `ok`
     * (fixtures) says nothing.
     *
     * @param OnlineReviewEventRow $event a `device.ready`
     */
    private static function readyWithoutCamera(array $event): bool
    {
        $camera = $event['payload']['camera'] ?? null;

        return is_array($camera) && ($camera['ok'] ?? null) === false;
    }

    /**
     * The devices of the run: the one holding the entry at its start (the last `device.ready` before it) and every
     * device that sent anything from the start on - but not a ready the server kept from the entry (a late phone's ready
     * by itself mid-run took nothing over: it only follows, no `takeover`)
     *
     * @param list<OnlineReviewEventRow> $events by moment
     * @return list<string>
     */
    private static function devicesOfTheRun(array $events, int $startMs): array
    {
        $readies = [];
        $devices = [];
        $refused = self::replayReadies(array_filter($events, static fn (array $event): bool => $event['type'] === OnlineEventType::DeviceReady->value), $startMs)['refused'];

        foreach ($events as $index => $event) {
            if (isset($refused[$index])) {
                continue;
            }

            if ($event['client_ms'] >= $startMs) {
                $devices[$event['device_id']] = true;
            } elseif ($event['type'] === OnlineEventType::DeviceReady->value) {
                $readies[] = $event;
            }
        }

        $holderAtStart = self::replayReadies($readies, $startMs)['holder'];

        if ($holderAtStart !== null) {
            $devices[$holderAtStart] = true;
        }

        return array_keys($devices);
    }

    /**
     * The readies replayed as the server took them (RecordOnlineEntryEventsHandler): in the order they reached it (then
     * the phone's order), the latest ready on the phones' clock (whole seconds - OnlineEntry::$readyAt) takes the entry
     * and an older one that arrived late does not; a ready the page sent by itself takes it only as OnlineAutoReadyRule
     * says, "before the start" by both clocks (the phone's and the arrival) - so two pages ready at once raise no
     * `takeover`, and a ready the server kept never counts as the one filming. `holder` = who holds it after them,
     * `refused` = the keys of the automatic readies it kept from the entry.
     *
     * @param array<int, OnlineReviewEventRow> $readies `device.ready` events, by moment
     * @return array{holder: null|string, refused: array<int, true>}
     */
    private static function replayReadies(array $readies, int $startMs): array
    {
        $order = array_keys($readies);
        usort($order, static fn (int $a, int $b): int => [$readies[$a]['received_at_ms'], $readies[$a]['client_ms'], $a] <=> [$readies[$b]['received_at_ms'], $readies[$b]['client_ms'], $b]);
        $holder = null;
        $holderPayload = null;
        $readySecond = null;
        $refused = [];

        foreach ($order as $index) {
            $event = $readies[$index];
            $second = intdiv($event['client_ms'], 1000);
            $beforeStart = $event['client_ms'] < $startMs && $event['received_at_ms'] < $startMs;

            if (OnlineAutoReadyRule::isAutomatic($event['payload']) && !OnlineAutoReadyRule::takesTheEntry($holder, $event['device_id'], $event['payload'], $holderPayload, $beforeStart)) {
                $refused[$index] = true;

                continue;
            }

            if ($readySecond !== null && $second < $readySecond) {
                continue;
            }

            $holder = $event['device_id'];
            $holderPayload = $event['payload'];
            $readySecond = $second;
        }

        return ['holder' => $holder, 'refused' => $refused];
    }

    /**
     * How often and how long (ms) something was down while the round ran: per device, from a `down` event to the next
     * of the `up` ones, counted from the start of the window. A down without its up lasts until the end of the window -
     * when it came in the run: one from before the start may be an earlier run's, and a later down of the same device in
     * the run means it came back meanwhile (a page of before stream RP recorded no return at a reload). Null when it
     * never was.
     *
     * @param list<OnlineReviewEventRow> $events by moment
     * @param list<OnlineEventType> $up
     * @return null|array{0: int, 1: int} count, milliseconds
     */
    private static function outage(array $events, OnlineEventType $down, array $up, int $fromMs, int $untilMs): null|array
    {
        /** @var array<string, int> $openSince device => when it went down */
        $openSince = [];
        $intervals = [];

        foreach ($events as $event) {
            $device = $event['device_id'];

            if ($event['type'] === $down->value) {
                if (!isset($openSince[$device]) || ($openSince[$device] < $fromMs && $event['client_ms'] >= $fromMs)) {
                    $openSince[$device] = $event['client_ms'];
                }
            } elseif (isset($openSince[$device]) && in_array(OnlineEventType::tryFrom($event['type']), $up, true)) {
                $intervals[] = [$openSince[$device], $event['client_ms']];
                unset($openSince[$device]);
            }
        }

        foreach ($openSince as $since) {
            if ($since >= $fromMs) {
                $intervals[] = [$since, max($since, $untilMs)];
            }
        }

        $count = 0;
        $milliseconds = 0;

        foreach ($intervals as [$since, $until]) {
            $clippedSince = max($since, $fromMs);
            $clippedUntil = min($until, $untilMs);

            if ($clippedSince <= $clippedUntil) {
                $count++;
                $milliseconds += $clippedUntil - $clippedSince;
            }
        }

        return $count === 0 ? null : [$count, $milliseconds];
    }
}
