<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Query\GetOnlineAdvanceRounds;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvancePermissionRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * Who may solve a round offline, and what stands in the way now (docs/features/online-competitions/venue-parts.md §7) -
 * the one place that decides it. Whoever may not gets the answer of something that does not exist (the callers' 404).
 */
readonly final class AdvanceSolving
{
    public function __construct(
        private OnlineTimelapseSettings $onlineTimelapseSettings,
        private OnlineAdvancePermissionRepository $permissionRepository,
        private OnlineAdvanceRunRepository $runRepository,
        private GetOnlineAdvanceRounds $getOnlineAdvanceRounds,
        private OnlineEntryRepository $onlineEntryRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The recording is the evidence: without the time-lapse's pictures, or in a round that films nothing, no round is
     * solved in advance - the page says so before the start
     */
    public function isRecordingPossible(OnlineRound $onlineRound): bool
    {
        return $this->onlineTimelapseSettings->isOn() && $onlineRound->usesCamera();
    }

    /**
     * The private address the hosts may hand out - null without one, and while it answers 404 anyway
     * (SolveAheadController)
     */
    public function addressTokenOf(OnlineRound $onlineRound): null|string
    {
        return $onlineRound->advanceAccess === OnlineAdvanceAccess::Link && $this->isRecordingPossible($onlineRound)
            ? $onlineRound->advanceToken
            : null;
    }

    /**
     * The hosts let this participant solve the round in advance - not yet a word about whether it is possible now
     */
    public function isAllowed(OnlineRound $onlineRound, CompetitionParticipant $participant): bool
    {
        return match ($onlineRound->advanceAccess) {
            OnlineAdvanceAccess::Off => false,
            OnlineAdvanceAccess::Everybody => true,
            OnlineAdvanceAccess::Chosen, OnlineAdvanceAccess::Link => $this->anyOfTheEntryIsPermitted($onlineRound, $participant),
        };
    }

    /**
     * The entry's newest run - a pair's/team's is its members' together. Null: none
     */
    public function runOf(string $roundId, CompetitionParticipant $participant): null|OnlineAdvanceRun
    {
        return $this->runsOf($roundId, $participant)[0] ?? null;
    }

    /**
     * @return list<OnlineAdvanceRun> all of the entry's, the newest first
     */
    public function runsOf(string $roundId, CompetitionParticipant $participant): array
    {
        $onlineEntry = $this->onlineEntryOf($roundId, $participant);

        return $onlineEntry === null ? [] : $this->runRepository->ofOnlineEntry($onlineEntry->id->toString());
    }

    /**
     * Their page of the round exists for them: allowed, or a run was made - narrowing the choice later never takes away a run
     * that has started
     */
    public function isOpenFor(OnlineRound $onlineRound, CompetitionParticipant $participant): bool
    {
        if ($this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $onlineRound->round->id->toString()) === null) {
            return false;
        }

        $run = $this->runOf($onlineRound->round->id->toString(), $participant);

        if ($run !== null && $run->startedAtMs !== null) {
            return true;
        }

        $window = AdvanceWindow::of($onlineRound, $this->clock->now());

        return $window->isOpen()
            && $this->isAllowed($onlineRound, $participant)
            && ($window->isAfter === false || $this->whatTheyHaveOf($onlineRound, $participant) === null);
    }

    /**
     * Whoever comes by the join link once the round is over may still solve it offline: the hosts let everybody of the round,
     * and offer the round on the link (OnlineJoinController, JoinOnlineRoundHandler)
     */
    public function takesJoinersAfterTheRound(OnlineRound $onlineRound): bool
    {
        return $onlineRound->joinOpen && $this->windowForJoiners($onlineRound)?->isAfter === true;
    }

    /**
     * What the join page may say of solving the round offline - null: nothing (not everybody may, nothing can be recorded, no
     * more may start, or not at this time)
     */
    public function windowForJoiners(OnlineRound $onlineRound): null|AdvanceWindow
    {
        if ($onlineRound->advanceAccess !== OnlineAdvanceAccess::Everybody || $this->isRecordingPossible($onlineRound) === false) {
            return null;
        }

        $window = AdvanceWindow::of($onlineRound, $this->clock->now());

        if ($window->isOpen() === false) {
            return null;
        }

        return $onlineRound->advanceLimit !== null && $this->getOnlineAdvanceRounds->startedEntries($onlineRound->round->id->toString()) >= $onlineRound->advanceLimit
            ? null
            : $window;
    }

    /**
     * They might have solved it on one of the days after the round and never began - whoever was in the round or has a result of
     * it missed nothing
     */
    public function hasMissedTheDaysAfter(OnlineRound $onlineRound, CompetitionParticipant $participant): bool
    {
        return AdvanceWindow::of($onlineRound, $this->clock->now())->isOver
            && $this->isAllowed($onlineRound, $participant)
            && $this->runOf($onlineRound->round->id->toString(), $participant)?->startedAtMs === null
            && $this->whatTheyHaveOf($onlineRound, $participant) === null;
    }

    /**
     * Their page and its requests answer: open for them, or only too late - whoever the hosts let solve it reads that the round
     * has begun (problem()), not that nothing is there. No card leads here any more (AdvanceCards).
     */
    public function isKnownTo(OnlineRound $onlineRound, CompetitionParticipant $participant): bool
    {
        return $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $onlineRound->round->id->toString()) !== null
            && ($this->isAllowed($onlineRound, $participant) || $this->isOpenFor($onlineRound, $participant));
    }

    /**
     * The official result is the person's own one, written by a released recording - a host's correction is none, whether made
     * when it was accepted or later
     */
    public function isOwnReleasedResult(string $onlineEntryId, RoundEntryResult $official): bool
    {
        return array_any(
            $this->runRepository->ofOnlineEntry($onlineEntryId),
            static fn (OnlineAdvanceRun $run): bool => $run->releasedAt !== null && $run->acceptedCorrected === false && $run->acceptedResult()->equals($official),
        );
    }

    /**
     * The entry solved the round in advance (or began to): no live run beside it - the round's page says so, and nothing of
     * a live run is taken (OnlineAccess, OnlineEntryResolver)
     */
    public function keepsOutOfTheLiveRound(string $roundEntryId): bool
    {
        return array_any($this->runRepository->ofRoundEntry($roundEntryId), static fn (OnlineAdvanceRun $run): bool => $run->keepsOutOfTheLiveRound());
    }

    /**
     * What stands in the way of starting now - null: nothing. A run prepared or going on has passed it.
     */
    public function problem(OnlineRound $onlineRound, CompetitionParticipant $participant): null|string
    {
        $now = $this->clock->now();
        $round = $onlineRound->round;

        if ($this->isAllowed($onlineRound, $participant) === false) {
            return OnlineAdvanceRefused::NOT_ALLOWED;
        }

        if ($this->isRecordingPossible($onlineRound) === false) {
            return OnlineAdvanceRefused::NO_RECORDING;
        }

        if ($participant->hasWithdrawnOnlineMediaConsent()) {
            return OnlineAdvanceRefused::CONSENT_WITHDRAWN;
        }

        $window = AdvanceWindow::of($onlineRound, $now);

        if ($window->isOpen() === false) {
            return $window->isOver ? OnlineAdvanceRefused::WINDOW_OVER : OnlineAdvanceRefused::ROUND_STARTED;
        }

        if ($window->isAfter) {
            $has = $this->whatTheyHaveOf($onlineRound, $participant);

            if ($has !== null) {
                return $has;
            }
        }

        if ($window->isBefore && $onlineRound->advanceFrom !== null && $now->setTimezone(new DateTimeZone($round->displayTimezone()))->format('Y-m-d') < $onlineRound->advanceFrom->format('Y-m-d')) {
            return OnlineAdvanceRefused::NOT_YET;
        }

        if ($onlineRound->advanceLimit !== null) {
            $onlineEntry = $this->onlineEntryOf($round->id->toString(), $participant);

            // Their own runs take no second place: another try a host gave is never refused for it
            if ($this->getOnlineAdvanceRounds->startedEntries($round->id->toString(), $onlineEntry?->id->toString()) >= $onlineRound->advanceLimit) {
                return OnlineAdvanceRefused::FULL;
            }
        }

        return null;
    }

    /**
     * After the round: whoever was in it while it ran, or has a result of it, does not solve it once more
     *
     * @return null|OnlineAdvanceRefused::TOOK_PART|OnlineAdvanceRefused::HAS_RESULT
     */
    private function whatTheyHaveOf(OnlineRound $onlineRound, CompetitionParticipant $participant): null|string
    {
        $roundId = $onlineRound->round->id->toString();
        $onlineEntry = $this->onlineEntryOf($roundId, $participant);

        if ($onlineEntry !== null && $this->getOnlineAdvanceRounds->tookPartLive($onlineEntry->id->toString())) {
            return OnlineAdvanceRefused::TOOK_PART;
        }

        $memberRound = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $roundId);
        $holder = $memberRound === null ? null : OnlineEntryHolder::teamOf($memberRound) ?? $memberRound;

        return $holder === null || $holder->officialResult()->isNone() ? null : OnlineAdvanceRefused::HAS_RESULT;
    }

    private function onlineEntryOf(string $roundId, CompetitionParticipant $participant): null|OnlineEntry
    {
        $memberRound = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $roundId);
        $row = $memberRound === null ? null : OnlineEntryHolder::rowOf($memberRound);

        return $row === null ? null : $this->onlineEntryRepository->ofEntry($row->id->toString());
    }

    /**
     * A pair/team may when one of its members may: there is one run for all of them
     */
    private function anyOfTheEntryIsPermitted(OnlineRound $onlineRound, CompetitionParticipant $participant): bool
    {
        $roundId = $onlineRound->round->id->toString();

        if ($this->permissionRepository->find($roundId, $participant->id->toString()) !== null) {
            return true;
        }

        $team = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $roundId)?->team;

        return $team !== null && $this->getOnlineAdvanceRounds->isTeamPermitted($roundId, $team->id->toString());
    }
}
