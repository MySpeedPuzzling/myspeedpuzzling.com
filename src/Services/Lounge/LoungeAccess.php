<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\LoungeOpens;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\LiveVideoVoice;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;

/**
 * Who gets into the lounge (docs/features/online-competitions/venue-parts.md §4 "Who gets in") - the one rule the
 * lounge's writes and reads ask, for the holder of a personal link:
 *
 * - **the lounge is open** (LoungeDay::isOpenAt(): from the first real start of a round of the day until 2 h after its last
 *   one, unless a host closed it or kept it open, never where the event has none) - else `closed`;
 * - **not taken out for the rest of the event** (LiveVideoBan of the participant or their player) - else `taken_out`;
 * - **not still solving**: entered in the link's round while its clock runs and without a standing finish there - else
 *   `still_solving`. "A standing finish" is the live board's (OnlineBoard - OnlineFinishRule's finish that stands, an
 *   official result, the pieces at time-up): somebody whose Done is undone is solving again and taken back to the round.
 *   People of the event who are not in the running round get in, also who solved it in advance; a round that ended lets
 *   everybody in. Whoever is recording a solve in advance right now is still solving (venue-parts.md §7);
 * - **done in a round of the day**, where the event's lounge opens for whoever has finished (LoungeOpens::Finished,
 *   notFinishedAmong()) - else `closed`: to them it has not opened yet.
 *
 * `fresh` (a handler under the lounge's lock) reads the board past its 2 s cache.
 *
 * **The rule holds when the lounge is read, not only when something is written** (stillSolvingAmong()): a camera turned
 * on while its person still waited for their round is left out of the lounge from the moment that round's start is
 * near (SOLVING_BEFORE_START_MS before a scheduled start - "Start in 10 s" at once) - their puzzle will be on it at GO.
 * nextChangeAt() says when the answer of that rule changes by the clock alone (no write, no signal), so a page reads then.
 * A microphone goes further: one opened before its person's round counts no longer from that moment on, also after their
 * Done - it never comes back without a tap (countingAmong()).
 *
 * @phpstan-import-type OnlinePersonRow from GetOnlinePeople
 */
final readonly class LoungeAccess
{
    // A scheduled start this near counts as running for the cameras of its entrants (stillSolvingAmong()): every "Start in
    // N s" at once, a start at a moment from this long before it (ScheduledStartKind::Moment may be hours ahead)
    public const int SOLVING_BEFORE_START_MS = 60_000;
    // A round of another day without a time limit, its clock never stopped: its entrants count as solving this long
    public const int UNSTOPPED_COUNTS_MS = 24 * 3_600_000;
    // Beside the round ids of solvingRoundsAmong(): no round of the day, so no strip keeps them
    private const string FILMING_IN_ADVANCE = 'advance';
    // A round that started so long before the lounge opened still counts as one of its day (recordedRoundOfToday())
    private const int SAME_DAY_BEFORE_OPENING_SECONDS = 12 * 3600;

    public function __construct(
        private LoungeDays $loungeDays,
        private OnlineBoard $onlineBoard,
        private LiveVideoBanRepository $liveVideoBanRepository,
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private AdvanceCamera $advanceCamera,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Of these participants, who is still solving now - isStillSolving() for many at once, over every online round of the
     * event, whatever its day (a round at 23:30 and one at 00:30 are two lounge days), whose clock runs or whose scheduled
     * start is at most SOLVING_BEFORE_START_MS away (not only the round a link is about): entered there (the event's
     * directory) and not on its live board - and whoever is filming a solve in advance (FILMING_IN_ADVANCE). Who solved a
     * round in advance is not solving it now. One board read per such round, nothing
     * without one. Somebody the directory does not know is not counted here (the viewers' filter leaves their camera out
     * anyway - LoungeVenue::withoutSecrets()).
     *
     * @param list<string> $participantIds
     * @return array<string, true> participant id (lowercase) => still solving
     */
    public function stillSolvingAmong(LoungeDay $day, array $participantIds): array
    {
        return array_map(static fn (array $rounds): true => true, $this->solving($day, $participantIds, inAdvanceToo: true));
    }

    /**
     * The same with the rounds they are solving (lowercase ids) - the strip of a round keeps those solving that very round.
     * Others are sent what comes of it, so it knows nothing of a solve in advance: whose camera stays off for one is
     * AdvanceCamera's.
     *
     * @param list<string> $participantIds
     * @return array<string, non-empty-list<string>> participant id (lowercase) => round ids
     */
    public function solvingRoundsAmong(LoungeDay $day, array $participantIds): array
    {
        return $this->solving($day, $participantIds, inAdvanceToo: false);
    }

    /**
     * @param list<string> $participantIds
     * @return array<string, non-empty-list<string>>
     */
    private function solving(LoungeDay $day, array $participantIds, bool $inAdvanceToo): array
    {
        if ($participantIds === []) {
            return [];
        }

        $people = [];

        foreach ($this->onlinePeopleDirectory->of($day->competitionId)['people'] as $row) {
            $people[$row['id']] = $row;
        }

        $nowMs = RoundClock::milliseconds($this->clock->now());
        $done = [];

        foreach ($this->solvingRoundsOf($day) as $roundId) {
            $done[$roundId] = [];

            foreach ($this->onlineBoard->of($roundId)['rows'] ?? [] as $row) {
                foreach ($row['ids'] as $id) {
                    $done[$roundId][$id] = true;
                }
            }
        }

        $solving = [];

        foreach ($participantIds as $participantId) {
            $participantId = strtolower($participantId);
            $person = $people[$participantId] ?? null;

            if ($person === null) {
                continue;
            }

            $solvedAhead = $inAdvanceToo ? self::solvedAhead($person) : [];

            if ($inAdvanceToo && $person['filmingUntilMs'] !== null && $person['filmingUntilMs'] > $nowMs) {
                $solving[$participantId][] = self::FILMING_IN_ADVANCE;
            }

            foreach ($done as $roundId => $finished) {
                if (
                    !isset($finished[$participantId])
                    && in_array($roundId, $person['rounds'], true)
                    && !in_array($roundId, $solvedAhead, true)
                ) {
                    $solving[$participantId][] = $roundId;
                }
            }
        }

        return $solving;
    }

    /**
     * Which of these open microphones count - the one rule for the pages' lists, their own page (`me.voice`), the places and
     * the writes: not of somebody still solving (stillSolvingAmong()), and **none opened before a round of its person began**
     * (openedBeforeTheirRound()): after their Done it waits for their own tap or a host's "Let speak". A voice of nobody
     * known (the control room's) always counts.
     *
     * @param list<LiveVideoVoice> $voices
     * @return list<LiveVideoVoice>
     */
    public function countingAmong(LoungeDay $day, array $voices): array
    {
        $solving = $this->stillSolvingAmong($day, LoungeVoices::participantsOf($voices));
        $before = $this->openedBeforeTheirRound($day, $voices);

        return array_values(array_filter(
            $voices,
            static fn (LiveVideoVoice $voice): bool => !in_array($voice, $before, true)
                && ($voice->participant === null || !isset($solving[strtolower($voice->participant->id->toString())])),
        ));
    }

    /**
     * The microphones opened before the start of a round their person is entered in, from SOLVING_BEFORE_START_MS before
     * that start on and for good - also when the round has ended, and whatever anybody else does. Any online round of the
     * event, whatever its day. Not a round they had solved in advance: they never solve it live, also once that result is
     * official (`recordedRounds`) - there their own start is the one (`filmedFromMs`). A start called off, moved or reset is no start any more: what it switched off is deleted
     * before (DropVoicesOfBeforeTheRound). In whole seconds, as both are kept; who solves opens none, so a tie is one
     * from before.
     *
     * @param list<LiveVideoVoice> $voices
     * @return list<LiveVideoVoice>
     */
    public function openedBeforeTheirRound(LoungeDay $day, array $voices): array
    {
        $holders = [];

        foreach ($voices as $index => $voice) {
            if ($voice->participant !== null) {
                $holders[$index] = ['participant' => $voice->participant->id->toString(), 'since' => $voice->allowedAt];
            }
        }

        $before = $this->takenBeforeTheirRound($day, $holders);

        return array_values(array_filter($voices, static fn (int $index): bool => isset($before[$index]), ARRAY_FILTER_USE_KEY));
    }

    /**
     * The same rule for anything a person holds in the lounge since a moment - a voice, a seat at a table (LoungeTables): held
     * since before the start of a round they are entered in (from SOLVING_BEFORE_START_MS before it on, for good) = does
     * not count. After their Done only their own tap takes it again.
     *
     * @template K of array-key
     * @param array<K, array{participant: string, since: \DateTimeImmutable}> $holders
     * @return array<K, true> the keys of those held from before their round
     */
    public function takenBeforeTheirRound(LoungeDay $day, array $holders): array
    {
        if ($holders === []) {
            return [];
        }

        $startedAt = $this->startedAt($day);

        $people = array_column($this->onlinePeopleDirectory->of($day->competitionId)['people'], null, 'id');
        $before = [];

        foreach ($holders as $key => $holder) {
            $person = $people[strtolower($holder['participant'])] ?? null;

            if ($person === null) {
                continue;
            }

            $starts = array_intersect_key($startedAt, array_flip(array_diff($person['rounds'], $person['recordedRounds'])));

            if ($person['filmedFromMs'] !== null) {
                $starts[] = intdiv($person['filmedFromMs'], 1000);
            }

            if ($starts !== [] && $holder['since']->getTimestamp() <= max($starts)) {
                $before[$key] = true;
            }
        }

        return $before;
    }

    /**
     * When the event's online rounds started, those whose start is at most SOLVING_BEFORE_START_MS away too
     *
     * @return array<string, int> round id (lowercase) => epoch seconds
     */
    private function startedAt(LoungeDay $day): array
    {
        $now = $this->clock->now();
        $startedAt = [];

        foreach ($day->eventRounds as $round) {
            $startedAtMs = RoundClock::fromRound($round, $now)->startedAtMs;

            if ($startedAtMs !== null && $startedAtMs - RoundClock::milliseconds($now) <= self::SOLVING_BEFORE_START_MS) {
                $startedAt[strtolower($round->id->toString())] = intdiv($startedAtMs, 1000);
            }
        }

        return $startedAt;
    }

    /**
     * Is this person recording a solve in advance now (docs/features/online-competitions/venue-parts.md §7)? Their table is
     * before a camera, its puzzle still to be solved by others - whichever of their devices sits in the lounge
     */
    public function isFilmingInAdvance(CompetitionParticipant $participant): bool
    {
        $person = $this->personOf($participant);

        return $person !== null && $person['filmingUntilMs'] !== null && $person['filmingUntilMs'] > RoundClock::milliseconds($this->clock->now());
    }

    /**
     * The round until whose end this person's camera is shown to nobody (AdvanceCamera) - for their own page
     */
    public function cameraStaysOffFor(CompetitionParticipant $participant): null|string
    {
        $person = $this->personOf($participant);

        return $person === null ? null : $this->advanceCamera->staysOffFor($person);
    }

    /**
     * Had this person recorded a round of this lounge's day in advance (in another event too, its result official or not)?
     * Their camera was off until it was over: nothing but their own tap turns it on again
     */
    public function recordedRoundOfToday(LoungeDay $day, CompetitionParticipant $participant): bool
    {
        $startedAt = $this->personOf($participant)['recordedRoundStartedAt'] ?? null;

        return $startedAt !== null && $startedAt >= $day->opensAt->getTimestamp() - self::SAME_DAY_BEFORE_OPENING_SECONDS;
    }

    /**
     * Of these participants, whose camera the lounge shows nobody now: still solving (stillSolvingAmong()), not done where it
     * opens for whoever has finished (notFinishedAmong()), solving a round in advance that has not ended (AdvanceCamera), or
     * in a round without the box picture that is not over (tablesKeptBackAmong())
     *
     * @param list<string> $participantIds
     * @return array<string, true> by participant id (lowercase)
     */
    public function withoutCameraAmong(LoungeDay $day, array $participantIds): array
    {
        $without = $this->stillSolvingAmong($day, $participantIds)
            + $this->notFinishedAmong($day, $participantIds)
            + $this->tablesKeptBackAmong($day, $participantIds);

        foreach ($participantIds === [] ? [] : $this->onlinePeopleDirectory->of($day->competitionId)['people'] as $person) {
            if (in_array($person['id'], $participantIds, true) && $this->advanceCamera->staysOffFor($person) !== null) {
                $without[$person['id']] = true;
            }
        }

        return $without;
    }

    /**
     * The event's rounds without the box picture (Unboxed) that are not over for everybody (solvingRoundsOf(): the clock
     * runs, the extra time too, or the start is near). A table of such a round shows the picture nobody has, and a Done can
     * be taken back until the clock ends - so until then nobody but the hosts gets the camera of anybody in it, whoever
     * looks: on no strip, in no lounge, on no Puzzle wall and no stage. Voices stay.
     *
     * @return list<string> round ids (lowercase)
     */
    public function roundsKeepingCameras(LoungeDay $day): array
    {
        return $day->withoutBoxPicture === [] ? [] : array_values(array_intersect($this->solvingRoundsOf($day), $day->withoutBoxPicture));
    }

    /**
     * Of these participants, whose table nobody but the hosts sees now: entered in one of roundsKeepingCameras()
     *
     * @param list<string> $participantIds
     * @return array<string, true> by participant id (lowercase)
     */
    public function tablesKeptBackAmong(LoungeDay $day, array $participantIds): array
    {
        $rounds = $this->roundsKeepingCameras($day);

        if ($rounds === [] || $participantIds === []) {
            return [];
        }

        $asked = array_flip(array_map(strtolower(...), $participantIds));
        $keptBack = [];

        foreach ($this->onlinePeopleDirectory->of($day->competitionId)['people'] as $person) {
            if (isset($asked[$person['id']]) && array_intersect($person['rounds'], $rounds) !== []) {
                $keptBack[$person['id']] = true;
            }
        }

        return $keptBack;
    }

    /**
     * @param OnlinePersonRow $person
     * @return list<string>
     */
    private static function solvedAhead(array $person): array
    {
        return array_column(array_filter($person['ahead'], static fn (array $run): bool => $run['started']), 'round');
    }

    /**
     * @return null|OnlinePersonRow
     */
    private function personOf(CompetitionParticipant $participant): null|array
    {
        $participantId = strtolower($participant->id->toString());

        return array_find(
            $this->onlinePeopleDirectory->of($participant->competition->id->toString())['people'],
            static fn (array $row): bool => $row['id'] === $participantId,
        );
    }

    /**
     * As of when solvingRoundsAmong() knows who is done (epoch ms): the oldest board it looks at - null when no round runs
     */
    public function boardsAsOfMs(LoungeDay $day): null|int
    {
        $asOf = [];

        foreach ($this->solvingRoundsOf($day) as $roundId) {
            $asOf[] = $this->onlineBoard->of($roundId)['asOfMs'] ?? null;
        }

        $asOf = array_filter($asOf, is_int(...));

        return $asOf === [] ? null : min($asOf);
    }

    /**
     * The event's online rounds whose entrants count as solving now (by id, lowercase): the clock runs (its extra time after
     * the limit too - extra-time.md: who has no row on its board keeps going), or its scheduled
     * start is at most SOLVING_BEFORE_START_MS away. A round of another day without a time limit whose clock nobody stopped
     * counts for UNSTOPPED_COUNTS_MS only - else whoever did not finish it would be "solving" on every later day.
     *
     * @return list<string>
     */
    public function solvingRoundsOf(LoungeDay $day): array
    {
        $nowMs = RoundClock::milliseconds($this->clock->now());
        $rounds = [];

        foreach ($day->eventRounds as $round) {
            $clock = $day->clockOf($round, $this->clock->now());

            if (
                $clock->isInExtraTime()
                || ($clock->status === RoundClock::RUNNING && (
                    $clock->endsAtMs !== null
                    || $clock->startedAtMs === null
                    || $nowMs - $clock->startedAtMs < self::UNSTOPPED_COUNTS_MS
                    || in_array($round, $day->rounds, true)
                ))
                || ($clock->status === RoundClock::SCHEDULED && $clock->startedAtMs !== null && $clock->startedAtMs - $nowMs <= self::SOLVING_BEFORE_START_MS)
            ) {
                $rounds[] = strtolower($round->id->toString());
            }
        }

        return $rounds;
    }

    /**
     * The next moment (epoch ms) at which who may be in the lounge changes by the clock alone - no write and no signal
     * marks it: the lounge closes, a scheduled start comes SOLVING_BEFORE_START_MS near, a running round's time runs out, its
     * extra time after the limit too. Null: none ahead. A start itself is one only while no round of the day has started: it
     * opens the lounge (its entrants count as solving already before it). A planned start is none: a round starts by its clock.
     */
    public function nextChangeAt(LoungeDay $day): null|int
    {
        $nowMs = RoundClock::milliseconds($this->clock->now());
        $moments = [RoundClock::milliseconds($day->closesAt())];
        $opens = $day->hasStartedAt($this->clock->now()) === false;

        foreach ($day->eventRounds as $round) {
            $clock = $day->clockOf($round, $this->clock->now());

            if ($clock->status === RoundClock::SCHEDULED && $clock->startedAtMs !== null) {
                $moments[] = $clock->startedAtMs - self::SOLVING_BEFORE_START_MS;

                if ($opens && in_array($round, $day->rounds, true)) {
                    $moments[] = $clock->startedAtMs;
                }
            }

            if ($clock->status === RoundClock::RUNNING && $clock->endsAtMs !== null) {
                $moments[] = $clock->endsAtMs;
            }

            if (($clock->status === RoundClock::RUNNING || $clock->isInExtraTime()) && $clock->extraEndsAtMs !== null) {
                $moments[] = $clock->extraEndsAtMs;
            }
        }

        $ahead = array_filter($moments, static fn (int $moment): bool => $moment > $nowMs);

        return $ahead === [] ? null : min($ahead);
    }

    /**
     * The lounge of the link's day - null without an online round
     */
    public function dayOf(OnlineAccessContext $access): null|LoungeDay
    {
        return $access->round === null ? null : $this->loungeDays->ofRound($access->round);
    }

    /**
     * Why the link's holder may not be in the lounge now - null: they may
     */
    public function refusal(OnlineAccessContext $access, LoungeDay $day, bool $fresh = false): null|string
    {
        return $this->refusalOf($day, $access->participant, $access->round, $access->entry !== null, $fresh, $access->clock);
    }

    /**
     * The same for a participant and the round their link is about (a handler under the lounge's lock: `fresh`)
     */
    public function refusalOf(
        LoungeDay $day,
        CompetitionParticipant $participant,
        null|CompetitionRound $round,
        bool $entered,
        bool $fresh = false,
        null|RoundClock $clock = null,
    ): null|string {
        $now = $this->clock->now();

        if ($day->isOpenAt($now) === false) {
            return 'closed';
        }

        if ($this->isTakenOut($participant)) {
            return 'taken_out';
        }

        // The round's clock with its extra time (extra-time.md) when the link's own is not at hand
        $clock ??= $round === null ? null : $day->clockOf($round, $now);

        if ($this->isFilmingInAdvance($participant) || $this->isStillSolving($participant, $round, $entered, $fresh, $clock)) {
            return 'still_solving';
        }

        return isset($this->notFinishedAmong($day, [$participant->id->toString()], $fresh)[strtolower($participant->id->toString())]) ? 'closed' : null;
    }

    /**
     * Whom the lounge lets in neither now nor before something changes: it is not open, or they have not finished (whoever is
     * solving is out by stillSolvingAmong())
     *
     * @param list<string> $participantIds
     * @return array<string, true> by participant id (lowercase)
     */
    public function notLetInAmong(LoungeDay $day, array $participantIds, bool $fresh = false): array
    {
        return $day->isOpenAt($this->clock->now())
            ? $this->notFinishedAmong($day, $participantIds, $fresh)
            : array_fill_keys(array_map(strtolower(...), $participantIds), true);
    }

    /**
     * Where the lounge opens for whoever has finished (LoungeOpens::Finished): of these participants, who has not - nobody
     * otherwise, and nothing is read. Done = in a round of the day that has started and is theirs:
     *
     * - a row on its board while it runs (a finish that stands, an official result, the pieces - OnlineBoard);
     * - the round is over for everybody, its extra time too: their time ran out, whatever they reported;
     * - they solved it in advance (nothing before its start: nobody learns of the puzzle).
     *
     * One done round is enough, so it stays open for them until their next one (stillSolvingAmong()). Who is in no round of
     * the day never finishes one. A Done taken back is no Done, a start taken back no start.
     *
     * @param list<string> $participantIds
     * @return array<string, true> by participant id (lowercase)
     */
    public function notFinishedAmong(LoungeDay $day, array $participantIds, bool $fresh = false): array
    {
        if ($day->opens !== LoungeOpens::Finished || $participantIds === []) {
            return [];
        }

        $now = $this->clock->now();
        $notFinished = array_fill_keys(array_map(strtolower(...), $participantIds), true);
        $over = [];

        foreach ($day->rounds as $round) {
            $roundId = strtolower($round->id->toString());
            $clock = $day->clockOf($round, $now);

            if (RoundStopwatchStatus::hasStarted($round->stopwatchStatus, $round->stopwatchStartedAt, $now) === false) {
                continue;
            }

            // Without a time limit only a host's stop ends it (RoundClock counts no limit as none left)
            $over[$roundId] = $round->minutesLimit === null
                ? $round->stopwatchStatus === RoundStopwatchStatus::STOPPED
                : $clock->status !== RoundClock::RUNNING && $clock->isInExtraTime() === false;

            if ($over[$roundId] === false) {
                foreach (($fresh ? $this->onlineBoard->fresh($roundId) : $this->onlineBoard->of($roundId))['rows'] ?? [] as $row) {
                    $notFinished = array_diff_key($notFinished, array_flip($row['ids']));
                }
            }
        }

        if ($over === [] || $notFinished === []) {
            return $notFinished;
        }

        foreach ($this->onlinePeopleDirectory->of($day->competitionId)['people'] as $person) {
            $done = [...array_intersect($person['rounds'], array_keys($over, true, true)), ...array_intersect(self::solvedAhead($person), array_keys($over))];

            if ($done !== []) {
                unset($notFinished[$person['id']]);
            }
        }

        return $notFinished;
    }

    public function isTakenOut(CompetitionParticipant $participant): bool
    {
        return $this->liveVideoBanRepository->isBanned(
            $participant->competition->id->toString(),
            $participant->id->toString(),
            $participant->player?->id->toString(),
            $this->clock->now(),
        );
    }

    public function isStillSolving(CompetitionParticipant $participant, null|CompetitionRound $round, bool $entered, bool $fresh = false, null|RoundClock $clock = null): bool
    {
        if ($round === null || $entered === false) {
            return false;
        }

        $clock ??= RoundClock::fromRound($round, $this->clock->now());

        // In the extra time after the limit (extra-time.md) whoever has no row on the board keeps going
        if ($clock->status !== RoundClock::RUNNING && $clock->isInExtraTime() === false) {
            return false;
        }

        $roundId = $round->id->toString();
        $board = $fresh ? $this->onlineBoard->fresh($roundId) : $this->onlineBoard->of($roundId);
        $participantId = strtolower($participant->id->toString());

        foreach ($board['rows'] ?? [] as $row) {
            if (in_array($participantId, $row['ids'], true)) {
                return false;
            }
        }

        $person = $this->personOf($participant);

        // Solved before the round ran: not solving it now
        return $person === null || in_array(strtolower($roundId), self::solvedAhead($person), true) === false;
    }
}
