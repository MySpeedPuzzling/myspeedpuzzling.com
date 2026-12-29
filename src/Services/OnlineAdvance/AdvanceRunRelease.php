<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineResultRefused;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\MessageHandler\RecordRoundResultsHandler;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultConfirmation;
use SpeedPuzzling\Web\Value\OnlineAdvanceReleaseProblem;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultChangeStatus;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Accepted runs become official results (docs/features/online-competitions/venue-parts.md §7, step 7): once the round has
 * ended by its own clock - never by its plan - through the official results' one write path, in the name of the host who
 * accepted, marked "Solved offline" (HasOfficialResult::$resultSolvedOfflineAt). Idempotent: a run is released once, and another result standing on the entry is never overwritten, only said on
 * the hosts' page. Called under the participants' lock (ReleaseAdvanceRuns, PublishRoundResults).
 */
readonly final class AdvanceRunRelease
{
    public function __construct(
        private OnlineAdvanceRunRepository $runRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private AdvanceRunEvidence $advanceRunEvidence,
        private RecordRoundResultsHandler $recordRoundResultsHandler,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    /**
     * A round that was planned and never ran: its hosts release by hand, after its planned end
     */
    public static function mayReleaseByHand(CompetitionRound $round, DateTimeImmutable $now): bool
    {
        return RoundClock::fromRound($round, $now)->isWaiting()
            && self::plannedEnd($round) <= $now;
    }

    public static function plannedEnd(CompetitionRound $round): DateTimeImmutable
    {
        return $round->startsAt->modify(sprintf('+%d minutes', $round->minutesLimit ?? OnlineAdvanceRun::NO_LIMIT_MINUTES));
    }

    /**
     * @return list<string> the changed entries' refs (OfficialResultsLiveUpdates::entriesChanged() after the commit)
     */
    public function release(CompetitionRound $round, bool $byHand = false): array
    {
        $now = $this->clock->now();

        if (RoundClock::fromRound($round, $now)->hasEnded() === false && ($byHand === false || self::mayReleaseByHand($round, $now) === false)) {
            return [];
        }

        $changed = [];

        foreach ($this->runRepository->heldOfRound($round->id->toString()) as $run) {
            // Read before another release that went first had committed (a host's click beside the planned message)
            if ($this->runRepository->getToChange($round->id->toString(), $run->id->toString())->isHeld() === false) {
                continue;
            }

            foreach ($this->releaseOne($round, $run, $now) as $ref) {
                $changed[] = $ref;
            }
        }

        return $changed;
    }

    /**
     * @return list<string>
     */
    private function releaseOne(CompetitionRound $round, OnlineAdvanceRun $run, DateTimeImmutable $now): array
    {
        $entry = $run->onlineEntry->entry;
        // Their account is gone meanwhile: the organiser who turned online timing on stands for the event
        $actor = $run->decidedBy ?? $round->competition->addedByPlayer;

        try {
            $officialEntry = OnlineResultConfirmation::entryOf($entry);
        } catch (OnlineResultRefused) {
            $officialEntry = null;
        }

        if ($officialEntry === null || $actor === null || $this->isNobodyLeft($officialEntry, $entry)) {
            return $this->failed($run, OnlineAdvanceReleaseProblem::Refused, 'no entry or nobody to act');
        }

        $result = $run->acceptedResult();
        $standing = $officialEntry->officialResult();

        if ($standing->isNone() === false && $standing->equals($result) === false) {
            return $this->failed($run, OnlineAdvanceReleaseProblem::OtherResult, 'another result stands');
        }

        $recorded = ($this->recordRoundResultsHandler)(new RecordRoundResults(
            competitionId: $round->competition->id->toString(),
            roundId: $round->id->toString(),
            actingPlayerId: $actor->id->toString(),
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: $officialEntry->entryRef(),
                field: RoundResultField::Result,
                from: $standing,
                to: $result,
            )],
            resultsOnly: true,
        ));
        $outcome = $recorded->outcomes[0] ?? null;

        if ($outcome === null || $outcome->status === RoundResultChangeStatus::Rejected) {
            return $this->failed($run, OnlineAdvanceReleaseProblem::Refused, $outcome->reason ?? 'no answer');
        }

        if ($outcome->status === RoundResultChangeStatus::Conflict) {
            return $this->failed($run, OnlineAdvanceReleaseProblem::OtherResult, $outcome->reason ?? 'conflict');
        }

        $officialEntry->markSolvedOffline($run->startedAt() ?? $run->createdAt);
        $run->release($now);
        $this->offerFinishPhoto($run);

        if ($run->firstTry !== null) {
            $run->onlineEntry->answerFirstTry($run->firstTry);
        }

        // The profile follows the official result from here on, as after a live round (venue-parts.md §1)
        $this->messageBus->dispatch(
            new AddOnlineResultToProfile($round->id->toString(), $entry->participant->id->toString()),
            [new DispatchAfterCurrentBusStamp()],
        );

        return $recorded->changedEntryRefs;
    }

    /**
     * The photo of the Done goes along to the profile: the live round's own stills are looked for around a confirmed tap,
     * which a run in advance has none of (OnlineResultPhotos)
     */
    private function offerFinishPhoto(OnlineAdvanceRun $run): void
    {
        if ($run->onlineEntry->resultPhotoMedia !== null) {
            return;
        }

        $finish = $this->advanceRunEvidence->finishPicture($run);

        if ($finish !== null) {
            $run->onlineEntry->resultPhotoMedia = $finish;
        }
    }

    /**
     * The solver is gone from the event (a deleted account too, whose own runs are dropped before) - of a pair/team only
     * when nobody is left: the entry stands on the captain's row, the result is everybody's
     */
    private function isNobodyLeft(CompetitionParticipantRound|CompetitionTeam $officialEntry, CompetitionParticipantRound $entry): bool
    {
        if ($officialEntry instanceof CompetitionParticipantRound) {
            return $entry->participant->isDeleted();
        }

        return array_all(
            $this->participantRoundRepository->findByTeam($officialEntry),
            static fn (CompetitionParticipantRound $member): bool => $member->participant->isDeleted(),
        );
    }

    /**
     * @return list<string>
     */
    private function failed(OnlineAdvanceRun $run, OnlineAdvanceReleaseProblem $problem, string $why): array
    {
        if ($run->releaseProblem !== $problem) {
            // The hosts read it on their page and try again; nothing for us to mend
            $this->logger->info('A solve recorded in advance could not become an official result', [
                'run_id' => $run->id->toString(),
                'problem' => $problem->value,
                'why' => $why,
            ]);
        }

        $run->releaseFailed($problem);

        return [];
    }
}
