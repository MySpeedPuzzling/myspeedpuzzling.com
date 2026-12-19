<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Who gets into the lounge (docs/features/online-competitions/venue-parts.md §4 "Who gets in") - the one rule the
 * lounge's writes and reads ask, for the holder of a personal link:
 *
 * - **the lounge is open** (LoungeDay::isOpenAt(): from the day's first round's start until 2 h after its last one, unless
 *   a host closed it or kept it open) - else `closed`;
 * - **not taken out for the rest of the event** (LiveVideoBan of the participant or their player) - else `taken_out`;
 * - **not still solving**: entered in the link's round while its clock runs and without a standing finish there - else
 *   `still_solving`. "A standing finish" is the live board's (OnlineBoard - OnlineFinishRule's finish that stands, an
 *   official result, the pieces at time-up): somebody whose Done is undone is solving again and taken back to the round.
 *   People of the event who are not in the running round get in; a round that ended lets everybody in.
 *
 * `fresh` (a handler under the lounge's lock) reads the board past its 2 s cache.
 *
 * **The rule holds when the lounge is read, not only when something is written** (stillSolvingAmong()): a camera turned
 * on while its person still waited for their round is left out of the lounge the moment that round's clock runs.
 */
final readonly class LoungeAccess
{
    public function __construct(
        private LoungeDays $loungeDays,
        private OnlineBoard $onlineBoard,
        private LiveVideoBanRepository $liveVideoBanRepository,
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Of these participants, who is still solving now - isStillSolving() for many at once, over every round of the day
     * whose clock runs (not only the round a link is about): entered there (the event's directory) and not on its live
     * board. One board read per running round, nothing without one. Somebody the directory does not know is not
     * counted here (the viewers' filter leaves their camera out anyway - LoungeVenue::withoutSecrets()).
     *
     * @param list<string> $participantIds
     * @return array<string, true> participant id (lowercase) => still solving
     */
    public function stillSolvingAmong(LoungeDay $day, array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        $now = $this->clock->now();
        $running = [];

        foreach ($day->rounds as $round) {
            if (RoundClock::fromRound($round, $now)->status === RoundClock::RUNNING) {
                $running[] = strtolower($round->id->toString());
            }
        }

        if ($running === []) {
            return [];
        }

        $roundsOf = [];

        foreach ($this->onlinePeopleDirectory->of($day->competitionId)['people'] as $row) {
            $roundsOf[$row['id']] = $row['rounds'];
        }

        $solving = [];

        foreach ($running as $roundId) {
            $done = [];

            foreach ($this->onlineBoard->of($roundId)['rows'] ?? [] as $row) {
                foreach ($row['ids'] as $id) {
                    $done[$id] = true;
                }
            }

            foreach ($participantIds as $participantId) {
                $participantId = strtolower($participantId);

                if (!isset($done[$participantId]) && in_array($roundId, $roundsOf[$participantId] ?? [], true)) {
                    $solving[$participantId] = true;
                }
            }
        }

        return $solving;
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

        if ($this->isStillSolving($participant, $round, $entered, $fresh, $clock)) {
            return 'still_solving';
        }

        return null;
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

        if ($clock->status !== RoundClock::RUNNING) {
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

        return true;
    }
}
