<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryEventRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineRoundOfParticipant;
use SpeedPuzzling\Web\Results\PartnersAtEvent;
use SpeedPuzzling\Web\Services\OnlineVenue\PartnersOfEvent;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Value\OnlineFinishRule;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * What a personal link opens (docs/features/online-competitions/README.md §5.4): the token is the access right - no
 * account, no session. A link of a draft competition works too (Test Cup #1 is one); a removed participant's link opens
 * nothing.
 *
 * The round the participant's page is about now, among the competition's rounds with online timing:
 * 1. a countdown or a running clock - a round the participant is entered in before one they are not (two rounds at once,
 *    such as divisions), then the earliest start (a running round before a scheduled one);
 * 2. else the next round not run yet, by schedule (`startsAt`) - a round whose organiser is late to start still counts. The
 *    participant's own next one comes first, also while a round of others is live (venue.md §3: who gave their place in
 *    the morning round to somebody is in the evening round, not "not entered in this round");
 * 3. else their own most recent one - its end or result, also while a round of others is live or still to come (venue.md §3:
 *    who was only in the morning round reads about that one all day, never "not entered in this round");
 * 4. else - entered in none - the live round, the next one or the most recent one of the others.
 * Between 2. and 3.: who checked in at the online venue and whose partners a host still has to confirm reads about that
 * round already, with its time (`awaits`, venue-parts.md §9) - they will be in it, "not entered in this round" of another one
 * looked like a failed check-in. Once that round counts down or runs it comes before 2.: a host's yes still lets them start. Who has no partner yet for a round, and nothing else, reads about that one (after 3.).
 * One exception to 2. and 3. while no live round is theirs: a round that ended while this participant was still
 * puzzling holds their page until they answered its end (`heldForEnd`, roundWithOpenEnd()) - the time's up screen and the pieces question of THAT round, before the
 * page moves on to the next round (organiser guide feedback 2026-12-12: "End now" on round 1 sent a puzzler still solving
 * straight to round 2's "You are not entered in this round", their end never asked).
 * Another exception to 2.: after a round they were in, the page stays with it - result, live results, lounge, time-lapse -
 * until they go on to their next one or it is time to get ready for it (roundToStayOn(), `nextRound`).
 * The participant may not be entered in it (`entry` null). In a pair/team round `entry` is the team's captain's row
 * (OnlineEntryHolder) - every member's link opens the team's one online entry.
 */
readonly final class OnlineAccess
{
    // How long a round's open end may hold a participant's page after the round ended (roundWithOpenEnd()) - long enough
    // to answer the pieces question, short enough that a page left alone shows the next round well before its start
    public const int END_HOLD_SECONDS = 15 * 60;

    // A page that stays with the round that ended goes on to the next one by itself this long before its planned start:
    // enough for the photo consent, the camera and the checks - and the latest moment the hosts can count who is ready
    public const int GET_READY_BEFORE_START_SECONDS = 20 * 60;

    // ... but not before this long after the end: a schedule that runs late must not take the result away at once. Nobody
    // misses a start by it - a countdown always comes first
    public const int STAY_AT_LEAST_SECONDS = 5 * 60;

    // ... and never longer than this after the end: the next day the link opens the next round, the result is under "Your
    // earlier rounds". Also how long it stays when nobody knows yet when the next one starts
    public const int STAY_AT_MOST_SECONDS = 6 * 3600;

    // Each person's page goes on at a second of its own within this: a hall of phones never reads at one moment
    public const int GO_ON_SPREAD_SECONDS = 60;

    public function __construct(
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private CompetitionParticipantRoundRepository $competitionParticipantRoundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineEntryEventRepository $onlineEntryEventRepository,
        private PartnersOfEvent $partnersOfEvent,
        private ClockInterface $clock,
        private AdvanceSolving $advanceSolving,
        private NextRoundTaps $nextRoundTaps,
    ) {
    }

    /**
     * @throws OnlineLinkNotFound
     */
    public function forToken(string $token): OnlineAccessContext
    {
        // Before the rows are read: the state's asOfMs must never be newer than what it holds
        $now = $this->clock->now();

        $participant = $this->competitionParticipantRepository->getByOnlineToken($token);

        if ($participant->isDeleted()) {
            throw new OnlineLinkNotFound();
        }

        $competition = $participant->competition;
        $onlineRounds = $this->onlineRoundRepository->ofCompetition($competition->id->toString());
        $participantId = $participant->id->toString();
        $live = self::liveOnlineRounds($onlineRounds, $now);
        // Whose rounds they are matters only with a live one: the round they are entered in comes first, and a live
        // round of others neither hides theirs nor ends their open end
        $entered = $this->firstEntered($participantId, $live);
        // Nothing of theirs is live: their own next round, wherever it stands among the others
        $next = $entered === null ? $this->nextOfTheirs($participantId, $onlineRounds, $now) : null;
        $others = $live[0] ?? self::waitingOrMostRecent($onlineRounds, $now);
        // Held against the round the event is at: with no other round after it, the open end is the page anyway
        $held = $entered === null ? $this->roundWithOpenEnd($participantId, $onlineRounds, $next->onlineRound ?? $others, $now) : null;
        $hasTeamRounds = array_any($onlineRounds, static fn (OnlineRound $onlineRound): bool => $onlineRound->round->category !== RoundCategory::Solo);
        $liveTeamRounds = array_values(array_filter($live, static fn (OnlineRound $onlineRound): bool => $onlineRound->round->category !== RoundCategory::Solo));
        // A pair or team round they are in with nobody: what they said at check-in (one answer for the whole event, only then)
        $partners = $hasTeamRounds && $entered === null && $held === null && ($next === null || $liveTeamRounds !== [] || self::isInWithNobody($next))
            ? $this->partnersOfEvent->of($competition->id->toString(), $participantId, $now)
            : [];
        // Their pair's round counts down or runs and no host has confirmed it yet: that one before any later round of theirs
        $awaited = self::lineIn($partners, $liveTeamRounds, PartnersAtEvent::TO_CONFIRM);

        if ($awaited !== null) {
            $next = null;
        } else {
            $awaited = match (true) {
                $next !== null => self::aboutRound($partners, $next->onlineRound),
                // In the live round with nobody: a host can still put them in a pair - that one before one that is over
                default => self::firstOf($partners, PartnersAtEvent::TO_CONFIRM) ?? self::lineIn($partners, $liveTeamRounds, PartnersAtEvent::NOBODY),
            };
        }

        // What comes next for them, entered there or not yet - until it begins their page may stay with the round that ended
        $toCome = $next !== null ? $next->onlineRound : self::onlineRoundOf($onlineRounds, $awaited);
        $stay = $toCome !== null && $held === null && RoundClock::ofOnlineRound($toCome, $now)->isWaiting()
            ? $this->roundToStayOn($participantId, $onlineRounds, $toCome, $next?->memberRound, $now)
            : null;
        $over = $entered === null && $next === null && $held === null && $awaited === null ? $this->mostRecentOfTheirs($participantId, $onlineRounds, $now) : null;

        if ($next === null && $over === null) {
            $awaited ??= self::firstOf($partners, PartnersAtEvent::NOBODY);
        }

        // Nothing of theirs to come, and the last thing was a round over before any host said who they play with
        $neverConfirmed = $hasTeamRounds && $entered === null && $held === null && $next === null && $awaited === null
            ? $this->partnersOfEvent->neverConfirmed($competition->id->toString(), $participantId, $now)
            : null;

        if ($neverConfirmed !== null && $over !== null) {
            $overClock = RoundClock::ofOnlineRound($over->onlineRound, $now);
            $over = $neverConfirmed->endsAtMs > self::endMs($overClock) ? null : $over;
        }

        $theirs = $entered ?? $held ?? $stay ?? $next ?? $over;
        $about = $awaited ?? ($theirs === null ? $neverConfirmed : null);
        $onlineRound = match (true) {
            $theirs !== null => $theirs->onlineRound,
            $about !== null => self::onlineRoundOf($onlineRounds, $about) ?? $others,
            default => $others,
        };
        $round = $onlineRound?->round;
        $memberRound = match (true) {
            $theirs !== null => $theirs->memberRound,
            // Live or not run yet, and they are entered in none of those (firstEntered(), nextOfTheirs() looked)
            $round === null || $live !== [] || $neverConfirmed !== null || RoundClock::fromRound($round, $now)->isWaiting() => null,
            default => $this->competitionParticipantRoundRepository->findOfParticipantInRound($participantId, $round->id->toString()),
        };
        $team = $memberRound === null ? null : OnlineEntryHolder::teamOf($memberRound);
        // Whether the captain's row holds the team's evidence is read only for a captain who is no longer one of the team
        // (rare): a solo round and a team with a valid captain cost no statement more
        $captain = $team?->onlineEntryRow();
        $captainHoldsAnEntry = $captain !== null
            && $team->hasValidOnlineCaptain() === false
            && $this->onlineEntryRepository->ofEntry($captain->id->toString()) !== null;
        $awaitsCaptain = $memberRound !== null && OnlineEntryHolder::awaitsCaptain($memberRound, $captainHoldsAnEntry);
        // A pair/team round: the team's captain's row holds the online entry (the member's own row until there is one);
        // a member row in no team is not entered there
        $entry = match (true) {
            $memberRound === null => null,
            $awaitsCaptain => $memberRound,
            default => OnlineEntryHolder::rowOf($memberRound),
        };

        // Solved in advance (venue-parts.md §7): no entry of the live round - the page says so instead, and everything that asks
        // for the entry (the clock's buttons, the camera, the hall's "still solving") has its answer. Asked only in a round
        // whose hosts allowed it once
        $solvedInAdvance = $entry !== null && $onlineRound->advanceEverAllowed && $this->advanceSolving->keepsOutOfTheLiveRound($entry->id->toString());

        if ($solvedInAdvance) {
            $entry = null;
            $team = null;
            $awaitsCaptain = false;
        }

        return new OnlineAccessContext(
            participant: $participant,
            competition: $competition,
            round: $round,
            onlineRound: $onlineRound,
            entry: $entry,
            clock: $onlineRound === null ? null : RoundClock::ofOnlineRound($onlineRound, $now),
            asOfMs: RoundClock::milliseconds($now),
            team: $team,
            awaitsCaptain: $awaitsCaptain,
            heldForEnd: $held !== null,
            onlineRoundIds: array_map(static fn (OnlineRound $onlineRound): string => $onlineRound->round->id->toString(), $onlineRounds),
            hasTeamRounds: $hasTeamRounds,
            teamRoundsToCome: array_values(array_filter(
                array_map(static fn (OnlineRound $onlineRound): CompetitionRound => $onlineRound->round, $onlineRounds),
                static fn (CompetitionRound $one): bool => $one->category !== RoundCategory::Solo && RoundClock::fromRound($one, $now)->isWaiting(),
            )),
            awaits: match (true) {
                // Solved in advance: that is what the page says, nobody is awaited for a round that is done
                $entry !== null || $solvedInAdvance => null,
                // In a pair or team round with nobody, whoever entered them and whatever was typed: never "not entered"
                ($awaited === null || $awaited->roundId !== $round?->id->toString()) => $memberRound !== null && $memberRound->team === null && $memberRound->round->category !== RoundCategory::Solo ? PartnersAtEvent::NOBODY : null,
                $awaited->state === PartnersAtEvent::TO_CONFIRM => PartnersAtEvent::TO_CONFIRM,
                default => PartnersAtEvent::NOBODY,
            },
            solvedInAdvance: $solvedInAdvance,
            notConfirmed: $theirs === null && $neverConfirmed !== null && $neverConfirmed->roundId === $round?->id->toString(),
            nextRound: $stay === null ? null : $toCome->round,
            staysUntilMs: $stay === null ? null : self::staysUntilMs(RoundClock::ofOnlineRound($stay->onlineRound, $now), $toCome, $participantId),
            earlierRoundEnded: array_any($onlineRounds, static fn (OnlineRound $one): bool => $one !== $onlineRound && RoundClock::ofOnlineRound($one, $now)->hasEnded()),
        );
    }

    /**
     * The round of theirs that ended last, while their page stays with it although another one of theirs is next
     * (README §5.4 "After a round") - null: the page is about the next one. Asked only with nothing of theirs live (a
     * countdown always wins) and no end still to be answered (roundWithOpenEnd()). It stays until
     * - staysUntilMs(): time to get ready for the next one (by the clocks, no statement);
     * - they went on since that end: the tap on "Get ready for …", everybody at once (the host's button, a countdown of the
     *   next round - both NextRoundTaps), or this very person's phone said "I'm ready" in the next round - so a countdown
     *   called off, a Reset or a start moved later never brings them back here.
     * Who took no part in it - their phone never ready, no result, not solved in advance - goes to the next one at once.
     * Costs two statements while it stays, none otherwise.
     *
     * @param list<OnlineRound> $onlineRounds
     * @param null|CompetitionParticipantRound $nextRow null: a host still has to confirm who they play with there (venue-parts.md §9)
     */
    private function roundToStayOn(string $participantId, array $onlineRounds, OnlineRound $next, null|CompetitionParticipantRound $nextRow, DateTimeImmutable $now): null|OnlineRoundOfParticipant
    {
        $nowMs = RoundClock::milliseconds($now);
        $ended = [];

        foreach ($onlineRounds as $onlineRound) {
            $clock = RoundClock::ofOnlineRound($onlineRound, $now);
            $endMs = $clock->hasEnded() ? self::endMs($clock) : null;

            if ($endMs !== null && self::staysUntilMs($clock, $next, $participantId) > $nowMs) {
                $ended[$onlineRound->round->id->toString()] = [$endMs, $onlineRound];
            }
        }

        if ($ended === []) {
            return null;
        }

        $wentOnAtMs = $this->nextRoundTaps->lastOf($participantId, $next->round->id->toString()) ?? 0;
        $ended = array_filter($ended, static fn (array $one): bool => $one[0] > $wentOnAtMs);
        $last = null;
        $lastEndMs = 0;

        foreach ($this->competitionParticipantRoundRepository->findOfParticipantInRounds($participantId, array_keys($ended)) as $memberRound) {
            [$endMs, $onlineRound] = $ended[$memberRound->round->id->toString()];

            if ($endMs > $lastEndMs && OnlineEntryHolder::rowOf($memberRound) !== null) {
                $last = new OnlineRoundOfParticipant($onlineRound, $memberRound);
                $lastEndMs = $endMs;
            }
        }

        $row = $last === null ? null : OnlineEntryHolder::rowOf($last->memberRound);

        if ($last === null || $row === null) {
            return null;
        }

        $rowId = $row->id->toString();
        $nextRowId = $nextRow?->id->toString() ?? '';
        $readyAt = $this->onlineEntryRepository->readyAtOfEntries([$rowId, $nextRowId]);

        // Their own row only: a pair's captain who is ready takes no partner's page along
        if (isset($readyAt[$nextRowId]) && RoundClock::milliseconds($readyAt[$nextRowId]) > $lastEndMs) {
            return null;
        }

        $result = (OnlineEntryHolder::teamOf($last->memberRound) ?? $last->memberRound)->officialResult();
        $tookPart = isset($readyAt[$rowId])
            || $result->isFinished()
            || $result->isUnfinished()
            || ($last->onlineRound->advanceEverAllowed && $this->advanceSolving->keepsOutOfTheLiveRound($rowId));

        return $tookPart ? $last : null;
    }

    /**
     * When a page that stays with an ended round goes on to the next one by itself: in time to get ready for a start that is
     * known (a league night's day or time may not be), else by the end alone - the same for the person every time it is asked
     */
    private static function staysUntilMs(RoundClock $ended, OnlineRound $next, string $participantId): int
    {
        $endMs = self::endMs($ended) ?? 0;
        $atMostMs = $endMs + self::STAY_AT_MOST_SECONDS * 1000;
        $untilMs = $next->round->isStartKnown()
            ? min($atMostMs, max(
                $endMs + self::STAY_AT_LEAST_SECONDS * 1000,
                RoundClock::milliseconds($next->round->startsAt) - self::GET_READY_BEFORE_START_SECONDS * 1000,
            ))
            : $atMostMs;

        return $untilMs + crc32(strtolower($participantId)) % self::GO_ON_SPREAD_SECONDS * 1000;
    }

    /**
     * @param list<OnlineRound> $onlineRounds
     */
    private static function onlineRoundOf(array $onlineRounds, null|PartnersAtEvent $line): null|OnlineRound
    {
        return $line === null ? null : array_find($onlineRounds, static fn (OnlineRound $onlineRound): bool => $onlineRound->round->id->toString() === $line->roundId);
    }

    private static function isInWithNobody(OnlineRoundOfParticipant $theirs): bool
    {
        return $theirs->memberRound->round->category !== RoundCategory::Solo && $theirs->memberRound->team === null;
    }

    /**
     * @param list<PartnersAtEvent> $partners by the rounds' start
     * @param PartnersAtEvent::TO_CONFIRM|PartnersAtEvent::NOBODY $state
     */
    private static function firstOf(array $partners, string $state): null|PartnersAtEvent
    {
        return array_find($partners, static fn (PartnersAtEvent $line): bool => $line->state === $state);
    }

    /**
     * @param list<PartnersAtEvent> $partners
     * @param list<OnlineRound> $live the earliest start first
     * @param PartnersAtEvent::TO_CONFIRM|PartnersAtEvent::NOBODY $state
     */
    private static function lineIn(array $partners, array $live, string $state): null|PartnersAtEvent
    {
        foreach ($live as $onlineRound) {
            $line = self::aboutRound($partners, $onlineRound);

            if ($line?->state === $state) {
                return $line;
            }
        }

        return null;
    }

    /**
     * @param list<PartnersAtEvent> $partners
     */
    private static function aboutRound(array $partners, OnlineRound $onlineRound): null|PartnersAtEvent
    {
        return array_find($partners, static fn (PartnersAtEvent $line): bool => $line->roundId === $onlineRound->round->id->toString() && in_array($line->state, [PartnersAtEvent::TO_CONFIRM, PartnersAtEvent::NOBODY], true));
    }

    /**
     * The round whose end this participant still owes an answer to - null almost always. Only asked when no live round
     * is the participant's own (a countdown or a running round they are entered in always wins: their next start must
     * never be missed; a live round of others, such as another division, has no start for them to miss) and a round other
     * than it ended less than END_HOLD_SECONDS ago (the most recent end first; overlapping rounds, such as
     * divisions, are each checked). It holds the page while the participant's end there is open: they are entered (the team's online entry in a pair/team round), their phone was ready
     * (`readyAt`), the round ran (a start), no Finished tap of the run counts (a tap not taken back, not followed by
     * "Keep puzzling" - `finish.button.continued`), no pieces were reported and the entry holds no
     * official result (a confirmed one a host removed is none). Whatever closes it - the pieces answer, a result entered by the organiser, the countdown of
     * the next round they are entered in, a Reset, the END_HOLD_SECONDS passing - lets the page move on. Costs a statement only in that narrow
     * window (the entry, its events).
     *
     * @param list<OnlineRound> $onlineRounds
     */
    private function roundWithOpenEnd(string $participantId, array $onlineRounds, null|OnlineRound $picked, DateTimeImmutable $now): null|OnlineRoundOfParticipant
    {
        if ($picked === null) {
            return null;
        }

        $nowMs = RoundClock::milliseconds($now);
        $ended = [];

        foreach ($onlineRounds as $onlineRound) {
            $clock = RoundClock::ofOnlineRound($onlineRound, $now);
            $endMs = $clock->hasEnded() ? self::endMs($clock) : null;

            // The round picked is never held on (no round after it - the page shows it anyway)
            if ($endMs !== null && $endMs >= $nowMs - self::END_HOLD_SECONDS * 1000 && $onlineRound !== $picked) {
                $ended[] = [$endMs, $onlineRound];
            }
        }

        // The most recent end first - rounds that overlap (divisions) each get their turn; usually there is one
        usort($ended, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        foreach ($ended as [, $onlineRound]) {
            $held = $this->openEndIn($participantId, $onlineRound, $now);

            if ($held !== null) {
                return $held;
            }
        }

        return null;
    }

    private function openEndIn(string $participantId, OnlineRound $ended, DateTimeImmutable $now): null|OnlineRoundOfParticipant
    {
        $clock = RoundClock::ofOnlineRound($ended, $now);
        $memberRound = $this->competitionParticipantRoundRepository->findOfParticipantInRound($participantId, $ended->round->id->toString());

        if ($memberRound === null || $clock->startedAtMs === null) {
            return null;
        }

        $team = OnlineEntryHolder::teamOf($memberRound);
        $row = OnlineEntryHolder::rowOf($memberRound);
        $resultHolder = $memberRound->round->category === RoundCategory::Solo ? $memberRound : $team;

        if ($row === null || $resultHolder === null || $resultHolder->officialResult()->isNone() === false) {
            return null;
        }

        $onlineEntry = $this->onlineEntryRepository->ofEntry($row->id->toString());

        // Confirmed without an official result (asked above): a host removed it - whoever kept puzzling owes the end as well
        if ($onlineEntry === null || $onlineEntry->readyAt === null || $onlineEntry->reportedPieces !== null) {
            return null;
        }

        // A finish that stands, of whichever device of the entry (OnlineFinishRule - venue.md §4: an undo or "Keep puzzling"
        // on one device takes back the taps of the others within the undo window too)
        $taps = OnlineFinishRule::tapsFromEvents($this->onlineEntryEventRepository->finishEventsOfRun($onlineEntry->id->toString(), $clock->startedAtMs));
        // Every tap of the run, one after the end too (as before two devices: the page answered its end)
        $finish = OnlineFinishRule::of($taps, keepPuzzlingTakesBack: true)->finish;

        return $finish !== null ? null : new OnlineRoundOfParticipant($ended, $memberRound);
    }

    /**
     * When the round ended: the organiser's stop or the time limit, whichever came first - in a round with extra time the
     * end of that (docs/features/online-competitions/extra-time.md), so a page holds on and stays from there
     */
    private static function endMs(RoundClock $clock): null|int
    {
        if ($clock->extraEndsAtMs !== null) {
            return $clock->extraEndsAtMs;
        }

        $ends = array_filter([$clock->stoppedAtMs, $clock->endsAtMs], static fn (null|int $ms): bool => $ms !== null);

        return $ends === [] ? null : min($ends);
    }

    /**
     * The rounds in a countdown or running, the earliest start first - a running round before a scheduled one; a tie
     * keeps the schedule's order
     *
     * @param list<OnlineRound> $onlineRounds by start (OnlineRoundRepository::ofCompetition())
     *
     * @return list<OnlineRound>
     */
    private static function liveOnlineRounds(array $onlineRounds, DateTimeImmutable $now): array
    {
        $live = [];

        foreach ($onlineRounds as $onlineRound) {
            $clock = RoundClock::ofOnlineRound($onlineRound, $now);

            if ($clock->isLive()) {
                $live[] = [$clock->startedAtMs ?? PHP_INT_MAX, $onlineRound];
            }
        }

        usort($live, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_column($live, 1);
    }

    /**
     * The first of the rounds the participant is entered in, with their row in it - a pair/team round only with their
     * pair/team (a member row in no team is not entered: OnlineEntryHolder). One live round of theirs, the usual
     * case, costs the one statement that reads their entry anyway.
     *
     * @param list<OnlineRound> $rounds the live ones, or the ended ones (mostRecentOfTheirs())
     */
    private function firstEntered(string $participantId, array $rounds): null|OnlineRoundOfParticipant
    {
        foreach ($rounds as $onlineRound) {
            $memberRound = $this->competitionParticipantRoundRepository->findOfParticipantInRound($participantId, $onlineRound->round->id->toString());

            if ($memberRound !== null && ($memberRound->round->category === RoundCategory::Solo || $memberRound->team !== null)) {
                return new OnlineRoundOfParticipant($onlineRound, $memberRound);
            }
        }

        return null;
    }

    /**
     * The participant's next round not run yet, with their row in it (a member row without its team counts: the page says
     * what is missing). Usually the first one - the one statement that reads their entry anyway.
     *
     * @param list<OnlineRound> $onlineRounds by start (OnlineRoundRepository::ofCompetition())
     */
    private function nextOfTheirs(string $participantId, array $onlineRounds, DateTimeImmutable $now): null|OnlineRoundOfParticipant
    {
        foreach ($onlineRounds as $onlineRound) {
            if (RoundClock::ofOnlineRound($onlineRound, $now)->isWaiting() === false) {
                continue;
            }

            $memberRound = $this->competitionParticipantRoundRepository->findOfParticipantInRound($participantId, $onlineRound->round->id->toString());

            if ($memberRound !== null) {
                return new OnlineRoundOfParticipant($onlineRound, $memberRound);
            }
        }

        return null;
    }

    /**
     * The participant's round that ended last by the schedule, with their row in it - a pair/team round only with their
     * pair/team. Asked only when nothing of theirs is live or still to come.
     *
     * @param list<OnlineRound> $onlineRounds by start (OnlineRoundRepository::ofCompetition())
     */
    private function mostRecentOfTheirs(string $participantId, array $onlineRounds, DateTimeImmutable $now): null|OnlineRoundOfParticipant
    {
        return $this->firstEntered($participantId, array_values(array_filter(
            array_reverse($onlineRounds),
            static fn (OnlineRound $onlineRound): bool => RoundClock::ofOnlineRound($onlineRound, $now)->hasEnded(),
        )));
    }

    /**
     * @param list<OnlineRound> $onlineRounds by start (OnlineRoundRepository::ofCompetition()), none of them live
     */
    private static function waitingOrMostRecent(array $onlineRounds, DateTimeImmutable $now): null|OnlineRound
    {
        $mostRecent = null;

        foreach ($onlineRounds as $onlineRound) {
            // The rounds come by start: the first one not run yet is the next one ...
            if (RoundClock::ofOnlineRound($onlineRound, $now)->isWaiting()) {
                return $onlineRound;
            }

            // ... and the last one that ended is the most recent
            $mostRecent = $onlineRound;
        }

        return $mostRecent;
    }
}
