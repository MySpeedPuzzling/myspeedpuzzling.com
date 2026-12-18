<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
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
 */
final readonly class LoungeAccess
{
    public function __construct(
        private LoungeDays $loungeDays,
        private OnlineBoard $onlineBoard,
        private LiveVideoBanRepository $liveVideoBanRepository,
        private ClockInterface $clock,
    ) {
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
