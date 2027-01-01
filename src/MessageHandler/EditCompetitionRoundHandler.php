<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantRules;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\RoundPuzzleFormatRefused;
use SpeedPuzzling\Web\Services\WholeTeamRounds;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\SecretPuzzlesWouldBeRevealed;
use SpeedPuzzling\Web\Exceptions\OfficialResultsProtected;
use SpeedPuzzling\Web\Exceptions\OnlineTimingInUse;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\RoundUnofficialResultRepository;
use SpeedPuzzling\Web\Query\GetRoundPuzzlePiecesCounts;
use SpeedPuzzling\Web\Services\CompetitionToolkit\PickRoundRecords;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use SpeedPuzzling\Web\Services\SecretRevealPreview;
use SpeedPuzzling\Web\Services\UnfinishedResults\UnfinishedResultsFollowRoundLimit;

#[AsMessageHandler]
readonly final class EditCompetitionRoundHandler
{
    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private SecretPuzzleHides $secretPuzzleHides,
        private ClockInterface $clock,
        private SecretRevealPreview $secretRevealPreview,
        private OfficialResultsGuard $officialResultsGuard,
        private OnlineRoundRepository $onlineRoundRepository,
        private PickRoundRecords $pickRoundRecords,
        private GetRoundPuzzlePiecesCounts $getRoundPuzzlePiecesCounts,
        private UnfinishedResultsFollowRoundLimit $unfinishedResultsFollowRoundLimit,
        private OnlineRoundEndSafetyNet $onlineRoundEndSafetyNet,
        private MessageBusInterface $messageBus,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionTeamRepository $teamRepository,
        private RoundUnofficialResultRepository $unofficialResultRepository,
        private OnlineCheckInRequestRepository $checkInRequestRepository,
        private NextRoundTaps $nextRoundTaps,
        private LoggerInterface $logger,
        private RoundNames $roundNames,
        private WholeTeamRounds $wholeTeamRounds,
    ) {
    }

    /**
     * Every check comes before anything is changed: a handler that throws after changing an entity is rolled back, but
     * the change stays in the entity manager and a later flush in the same request would write it.
     *
     * @throws CompetitionRoundNotFound a round of another event
     * @throws SecretPuzzlesWouldBeRevealed
     * @throws OfficialResultsProtected
     * @throws WholeTeamsRegistered
     * @throws OnlineTimingInUse a round using online timing with somebody in it changed to another category
     * @throws RoundPuzzleFormatRefused `pick` with K outside 1..N, on a round using online timing, or breaking an
     *                                  entry's per-puzzle record
     */
    public function __invoke(EditCompetitionRound $message): void
    {
        // Locks the round, then its secret puzzles - waits for every other change of them, then reads fresh
        // (SecretPuzzleHides)
        $this->secretPuzzleHides->lockRoundsForChange([$message->roundId]);

        $round = $this->competitionRoundRepository->get($message->roundId);

        if ($round->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new CompetitionRoundNotFound();
        }

        $now = $this->clock->now();

        // Kept fields come from the round as it is now, under the lock - never from a read before it
        $keep = static fn (string $field): bool => in_array($field, $message->keepFields, true);
        $startsAt = $keep('startsAt') ? $round->startsAt : $message->startsAt;
        // Null = as the round has it now, under the lock
        $dayKnown = $keep('startsAt') ? $round->dayKnown : ($message->dayKnown ?? $round->dayKnown);
        $category = $keep('category') ? $round->category : $message->category;
        // Null = the round's delay as it is now, under the lock
        $revealDelayMinutes = $message->revealDelayMinutes ?? $round->revealDelayMinutes;
        // Null = the round's stopwatch reveal delay as it is now, under the lock. No confirmation: it is read by the next
        // stopwatch start only (and that start's confirmation names it - SecretRevealPreview::stopwatchStartHash()), a
        // reveal moment already written never moves
        $stopwatchRevealDelayMinutes = $message->stopwatchRevealDelayMinutes ?? $round->stopwatchRevealDelayMinutes;

        // Official results and qualified marks belong to the round's kind of entries (people or pairs/teams) - checked
        // before anything changes
        if ($category !== $round->category && $this->officialResultsGuard->countEntriesWithOfficialDataInRound($round->id->toString()) > 0) {
            throw new OfficialResultsProtected(OfficialResultsProtected::ROUND_CATEGORY_LOCKED);
        }

        // A round using online timing keeps its category (docs/features/online-competitions/join-link.md §3.3): its online
        // entries hang on its kind of entries - a person's row in a solo round, a team's captain's row in a pair/team round.
        // With nobody in it yet (a duplicated date, a season set up ahead) there is nothing to hang on.
        if (
            $category !== $round->category
            && $this->onlineRoundRepository->ofRound($round->id->toString()) !== null
            && $this->isSomebodyIn($round)
        ) {
            throw new OnlineTimingInUse(OnlineTimingInUse::ROUND_CATEGORY, [$round->name]);
        }

        RoundPuzzleReveal::assertValidDelay($revealDelayMinutes);
        RoundPuzzleReveal::assertValidDelay($stopwatchRevealDelayMinutes);

        // The round's format (competition toolkit A2) - only when the caller sends one; checked before anything changes:
        // K within the round's puzzles, and a round using online timing stays "one result for the round" (its compete
        // page is built around one puzzle)
        if ($message->puzzleFormat !== null) {
            $puzzlesCount = $round->roundPuzzles->count();
            CompetitionRound::assertPuzzleFormat($message->puzzleFormat, $message->puzzlesToSolve, $puzzlesCount);

            if (
                $message->puzzleFormat === RoundPuzzleFormat::Pick
                && $this->onlineRoundRepository->ofRound($round->id->toString()) !== null
            ) {
                throw new RoundPuzzleFormatRefused(RoundPuzzleFormatRefused::ONLINE_TIMING, $message->puzzlesToSolve ?? 0, $puzzlesCount);
            }

            // Entries' per-puzzle records (competition toolkit A3) stay valid: a change of the format or K that would
            // break one is refused - the organiser clears or corrects those results first. Records exist on `pick`
            // rounds only; RecordRoundResults reads the round FOR SHARE, so none is written while this lock is held
            $toSolve = $message->puzzleFormat === RoundPuzzleFormat::Pick ? $message->puzzlesToSolve : null;

            if ($round->puzzleFormat === RoundPuzzleFormat::Pick && ($message->puzzleFormat !== $round->puzzleFormat || $toSolve !== $round->puzzlesToSolve)) {
                $roundId = $round->id->toString();
                $broken = $this->pickRoundRecords->countRecordsBrokenBy($roundId, $message->puzzleFormat, $toSolve, $this->getRoundPuzzlePiecesCounts->ofRounds([$roundId]));

                if ($broken > 0) {
                    throw new RoundPuzzleFormatRefused(RoundPuzzleFormatRefused::CONFLICTS_WITH_RESULTS, $toSolve ?? 0, $puzzlesCount, $broken);
                }
            }
        }

        // Null = the round's expected team size as it is now, under the lock; checked before anything changes. Only a
        // team round has one - a solo or pair round has none, whatever was sent (a round changed away from team loses it)
        $teamSize = $category === RoundCategory::Team
            ? ($message->clearTeamSize ? null : ($message->teamSize ?? $round->teamSize))
            : null;
        if (ParticipantRules::isValidTeamSize($teamSize) === false) {
            throw new \InvalidArgumentException('A team size is 2 to 20 people.');
        }

        // What a registered pair or team is stays as it is while one is registered
        $this->wholeTeamRounds->assertTeamMayChange($round, $category, $teamSize);
        $teamSizeBefore = $round->expectedTeamSize();

        // The round's automatic reveal (start + delay) moved earlier lets its secret puzzles out earlier than planned -
        // only on a yes for exactly that list (SecretRevealPreview), checked again here, after the locks. A later moment
        // never reveals anything early.
        if ($message->refuseToReveal || $message->confirmedRevealHash !== null) {
            $revealed = $this->secretRevealPreview->byChangingRound($round, $startsAt, $revealDelayMinutes, $dayKnown);

            if (SecretRevealPreview::refuses($revealed, $message->refuseToReveal, $message->confirmedRevealHash)) {
                throw new SecretPuzzlesWouldBeRevealed($revealed);
            }
        }

        // A puzzle already revealed by this round's automatic reveal is public - a start moved later or a longer delay
        // must not hide it again: its reveal stays at the moment it came out. Computed with the round's start and delay
        // as they are now, before the edit below changes them.
        foreach ($round->roundPuzzles as $roundPuzzle) {
            $revealsAt = $roundPuzzle->revealsAt();

            if ($roundPuzzle->hideUntilRoundStarts && $roundPuzzle->revealMode === RoundPuzzleReveal::Automatic && $revealsAt !== null && $revealsAt <= $now) {
                $roundPuzzle->pinRevealAt($revealsAt);
            }
        }

        $minutesLimitBefore = $round->minutesLimit;
        $startsAtBefore = $round->startsAt->getTimestamp();
        $startWasKnown = $round->isStartKnown();

        $round->edit(
            name: $keep('name') ? $round->name : $message->name,
            minutesLimit: $keep('minutesLimit') ? $round->minutesLimit : $message->minutesLimit,
            startsAt: $startsAt,
            timezone: $keep('timezone') ? $round->displayTimezone() : $message->timezone,
            badgeBackgroundColor: $keep('badgeBackgroundColor') ? $round->badgeBackgroundColor : $message->badgeBackgroundColor,
            badgeTextColor: $keep('badgeTextColor') ? $round->badgeTextColor : $message->badgeTextColor,
            category: $category,
            resultsLink: $keep('resultsLink') ? $round->resultsLink : $message->resultsLink,
            // A kept start stays as known as it was
            startTimeKnown: $keep('startsAt') ? $round->startTimeKnown : $message->startTimeKnown,
            dayKnown: $dayKnown,
            generatedName: $keep('name') ? null : $this->roundNames->counted($message->name, $message->generatedName),
        );
        $round->changeRevealDelay($revealDelayMinutes);
        $round->changeStopwatchRevealDelay($stopwatchRevealDelayMinutes);

        // The organiser saved the time limit themselves - one a player typed is theirs from now on
        // (unfinished-results-plan.md "Typed time limit"); a kept limit stays as it came
        if ($keep('minutesLimit') === false) {
            $round->minutesLimitSetByOrganiser();
        }

        // The time limit is the same for everyone in the round - its unfinished results follow it
        if ($round->minutesLimit !== $minutesLimitBefore) {
            $this->unfinishedResultsFollowRoundLimit->follow($round);

            // A started online round ends at another moment now: its safety net and its publishing by itself are planned
            // for the new end (after the commit) - the ones planned for the old end stop by themselves
            $onlineRound = $this->onlineRoundRepository->ofRound($round->id->toString());

            if ($onlineRound !== null) {
                $this->onlineRoundEndSafetyNet->plan($onlineRound, $now);
            }
        }

        if ($startWasKnown && $startsAtBefore - OnlineAccess::GET_READY_BEFORE_START_SECONDS <= $now->getTimestamp()) {
            $this->whoeverGotReadyStays($round, $now);
        }

        // An ended round may run or wait again: a camera its solvers in advance turned on since goes off (AdvanceCameraOff)
        if ($round->minutesLimit !== $minutesLimitBefore || $round->startsAt->getTimestamp() !== $startsAtBefore) {
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($round->competition->id->toString()), [new DispatchAfterCurrentBusStamp()]);
        }

        // Null for a solo or pair round (a pair always has 2)
        $round->changeTeamSize($teamSize);
        $this->wholeTeamRounds->followTeam($round, $teamSizeBefore);

        if ($message->puzzleFormat !== null) {
            $round->changePuzzleFormat($message->puzzleFormat, $message->puzzlesToSolve);
        }

        // An automatic reveal follows the round's start and its delay - the puzzles it keeps secret on the whole site
        // follow too (a longer delay hides them longer). Scheduled and manual reveals are the organiser's own and stay
        // where they are.
        foreach ($round->roundPuzzles as $roundPuzzle) {
            $this->secretPuzzleHides->resync($roundPuzzle->puzzle);
        }
    }

    /**
     * It was time to get ready and the pages went on to this round by themselves (README §5.4 "After a round"): a start moved
     * later now must not send anybody back to the result in the middle of their set-up. Whose round ended less than
     * STAY_AT_LEAST_SECONDS ago was still there - and stays. No write per person, and none when the start is not ahead.
     */
    private function whoeverGotReadyStays(CompetitionRound $round, DateTimeImmutable $now): void
    {
        if ($round->startsAt <= $now && $round->isStartKnown()) {
            return;
        }

        try {
            $this->nextRoundTaps->recordForEverybody($round->id->toString(), RoundClock::milliseconds($now) - OnlineAccess::STAY_AT_LEAST_SECONDS * 1000);
        } catch (\Throwable $e) {
            $this->logger->warning('Who was getting ready for a round was not stored - its later start may show them the round before again', [
                'round_id' => $round->id->toString(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * An entry, a team, a time sent in for it afterwards (typed for its kind of entries), or somebody waiting at the
     * event's venue: a host's yes enters them in its solo rounds (AnswerVenueCheckInRequestHandler) - their request names
     * the event, never a round
     */
    private function isSomebodyIn(CompetitionRound $round): bool
    {
        return $this->participantRoundRepository->findByRound($round) !== []
            || $this->teamRepository->findByRound($round) !== []
            || $this->unofficialResultRepository->ofRound($round->id->toString()) !== []
            || ($round->category === RoundCategory::Solo && $this->checkInRequestRepository->isAnybodyWaiting($round->competition->id->toString()));
    }
}
