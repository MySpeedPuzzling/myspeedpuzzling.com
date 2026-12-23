<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use Doctrine\DBAL\Exception as DbalException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\OnlineResultRefused;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\MessageHandler\RecordRoundResultsHandler;
use SpeedPuzzling\Web\Query\GetOnlineEntryRecordedMoments;
use SpeedPuzzling\Web\Results\ConfirmedOnlineResult;
use SpeedPuzzling\Web\Results\RecordedRoundResults;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineExtraTime;
use SpeedPuzzling\Web\Value\OnlineReviewAssessment;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultChangeStatus;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Confirming a participant's online result (docs/features/online-competitions/README.md §5.9) - the one code path of
 * the reviewer's confirmation (ConfirmOnlineResultHandler) and of the automatic one (join-link.md §3.2,
 * OnlineAutoConfirmation). Called inside their handler's transaction, under the event's participants lock.
 *
 * - decide(): what the confirmation asks for, checked before anything is written - exactly one of a moment and pieces,
 *   the round has started, a finish moment lies between the start and the end and is one the phone recorded
 *   (GetOnlineEntryRecordedMoments), a detected moment never in a `shadow` round. Its official time is
 *   floor((moment − start) / 1000) s.
 * - record(): the official result through the one write path - RecordRoundResultsHandler, called directly (same
 *   transaction, same lock) with one change (`from` = the result the caller saw: a result entered meanwhile is a
 *   conflict, never overwritten); only then the online entry takes the decision - a reviewer's (OnlineEntry::confirm())
 *   or the automatic one (OnlineEntry::confirmAutomatically(), no reviewer). The same decision again writes nothing.
 * - withdraw(): the automatic result whose tap the puzzler took back is cleared through the same write path, and the
 *   online entry is pending again (OnlineAutoConfirmation).
 * - entryOf() / entryRef(): which round entry an online result goes to - the ONE place of that choice: a solo round's
 *   entry is the person's own row (`participant_round:<id>`), a pair/team round's is the team (`team:<id>`, join-link.md
 *   §3.3) - whichever member's row the caller holds. A member row of a pair/team round in no team (taken out of it) has
 *   nothing to write to: refused `entry_not_found`.
 */
readonly final class OnlineResultConfirmation
{
    public function __construct(
        private GetOnlineEntryRecordedMoments $getOnlineEntryRecordedMoments,
        private RecordRoundResultsHandler $recordRoundResultsHandler,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * The entry carrying the official result (HasOfficialResult) of a member's row - the row itself, or the team
     *
     * @throws OnlineResultRefused a pair/team round's member row in no team
     */
    public static function entryOf(CompetitionParticipantRound $memberRound): CompetitionParticipantRound|CompetitionTeam
    {
        if ($memberRound->round->category === RoundCategory::Solo) {
            return $memberRound;
        }

        return $memberRound->team ?? throw OnlineResultRefused::rejectedByOfficialResults('entry_not_found');
    }

    /**
     * @throws OnlineResultRefused a pair/team round's member row in no team
     */
    public static function entryRef(CompetitionParticipantRound $memberRound): RoundEntryRef
    {
        return self::entryOf($memberRound)->entryRef();
    }

    /**
     * @return array{RoundEntryResult, null|int, OnlineConfirmedSource} the official result, the moment, its source
     * @throws OnlineResultRefused
     */
    public function decide(
        OnlineRound $onlineRound,
        OnlineEntry $onlineEntry,
        null|int $momentMs,
        OnlineConfirmedSource $source,
        null|int $pieces,
        DateTimeImmutable $now,
    ): array {
        // `shadow`: the detection is never shown - the review offers no detected moment, and none is taken
        if ($source === OnlineConfirmedSource::Detection && $onlineRound->detectionMode === OnlineDetectionMode::Shadow) {
            throw OnlineResultRefused::because(OnlineResultRefused::DETECTION_NOT_SHOWN);
        }

        // Exactly one of them: a finish moment, or the pieces placed of an unfinished puzzle
        if (($momentMs === null) === ($pieces === null)) {
            throw OnlineResultRefused::because(OnlineResultRefused::INVALID_CONFIRMATION);
        }

        // A count is the reviewer's own - no device moment behind it
        if ($momentMs === null && $source !== OnlineConfirmedSource::Reviewer) {
            throw OnlineResultRefused::because(OnlineResultRefused::INVALID_CONFIRMATION);
        }

        // With its extra time (docs/features/online-competitions/extra-time.md): a finish in it counts, marked
        $clock = RoundClock::ofOnlineRound($onlineRound, $now);
        $startedAtMs = $clock->startedAtMs;

        // Nobody finished or ran out of time in a round that has not started
        if ($startedAtMs === null || $clock->status === RoundClock::WAITING || $clock->status === RoundClock::SCHEDULED) {
            throw OnlineResultRefused::because(OnlineResultRefused::ROUND_NOT_STARTED);
        }

        if ($momentMs === null) {
            assert($pieces !== null);

            // Kept going past the limit and did not finish: after everybody who stopped at it (extra-time.md)
            $keptGoing = $clock->extraEndsAtMs !== null
                && OnlineExtraTime::keptGoing($clock, $this->getOnlineEntryRecordedMoments->standingStop($onlineEntry->id->toString(), $startedAtMs));

            return [RoundEntryResult::unfinished($pieces)->withExtraTime($keptGoing), null, OnlineConfirmedSource::Reviewer];
        }

        if ($momentMs < $startedAtMs) {
            throw OnlineResultRefused::because(OnlineResultRefused::MOMENT_BEFORE_START);
        }

        // A finish after the end does not count (README §5.10) - the end is the stop or the time limit, whichever came first,
        // or the end of the extra time
        if ($clock->finalEndsAtMs() !== null && $momentMs > $clock->finalEndsAtMs()) {
            throw OnlineResultRefused::because(OnlineResultRefused::MOMENT_AFTER_END);
        }

        if ($this->getOnlineEntryRecordedMoments->isRecorded($onlineEntry->id->toString(), $source, $momentMs) === false) {
            throw OnlineResultRefused::because(OnlineResultRefused::MOMENT_NOT_RECORDED);
        }

        return [
            RoundEntryResult::finished(intdiv($momentMs - $startedAtMs, 1000))->withExtraTime(OnlineExtraTime::finishedInExtraTime($clock, $momentMs)),
            $momentMs,
            $source,
        ];
    }

    /**
     * @param array{RoundEntryResult, null|int, OnlineConfirmedSource} $decision decide()'s answer
     * @param Player $actor the player the official result's write goes through (the reviewer, credited as its "entered
     *                      by"; for the automatic confirmation the organiser who turned online timing on - it only
     *                      authorises the write, the result's "entered by" stays empty: OnlineAutomaticResult)
     * @param null|Player $reviewer null = the automatic confirmation
     *
     * @throws OnlineResultRefused nothing was written
     */
    public function record(
        OnlineRound $onlineRound,
        CompetitionParticipantRound $entry,
        OnlineEntry $onlineEntry,
        array $decision,
        RoundEntryResult $seenResult,
        Player $actor,
        null|Player $reviewer,
        DateTimeImmutable $now,
    ): ConfirmedOnlineResult {
        [$result, $momentMs, $source] = $decision;
        $officialEntry = self::entryOf($entry);
        $recorded = $this->write($onlineRound, $officialEntry, $seenResult, $result, $actor, automatic: $reviewer === null);
        $status = $recorded->outcomes[0]->status;
        $automatic = $reviewer === null;
        $sameDecision = $status === RoundResultChangeStatus::Unchanged
            && $onlineEntry->reviewStatus === OnlineReviewStatus::Confirmed
            && $onlineEntry->confirmedMomentMs === $momentMs
            && $onlineEntry->confirmedSource === $source
            && ($onlineEntry->autoConfirmedAt !== null) === $automatic;

        if ($sameDecision === false) {
            if ($reviewer === null) {
                $onlineEntry->confirmAutomatically($momentMs, $source, $now);
            } else {
                // Never before the write it made (isConfirmedResult())
                $onlineEntry->confirm($momentMs, $source, $reviewer, max($now, $officialEntry->resultEnteredAt ?? $now));
            }
        }

        $this->queueProfile($entry);

        return new ConfirmedOnlineResult(
            status: $status,
            entryRef: $officialEntry->entryRef()->toString(),
            result: $result,
            momentMs: $momentMs,
            source: $source,
            changedEntryRefs: $recorded->changedEntryRefs,
            reviewRecorded: $sameDecision === false,
        );
    }

    /**
     * The automatic result whose finish the puzzler took back: no official result, nothing decided
     *
     * @param RoundEntryResult $seenResult what the automatic confirmation wrote
     * @param Player $actor only authorises the write, as for the automatic confirmation
     * @return list<string> the RoundEntryRef strings of the changed round entries
     *
     * @throws OnlineResultRefused nothing was written
     * @throws DbalException|\DomainException|\LogicException what the checks did not foresee
     */
    public function withdraw(OnlineRound $onlineRound, CompetitionParticipantRound $entry, OnlineEntry $onlineEntry, RoundEntryResult $seenResult, Player $actor): array
    {
        $recorded = $this->write($onlineRound, self::entryOf($entry), $seenResult, RoundEntryResult::none(), $actor, automatic: true);
        $onlineEntry->withdrawAutomaticConfirmation();
        $this->queueProfile($entry);

        return $recorded->changedEntryRefs;
    }

    /**
     * What a confirmation recorded: the confirmed moment's time, or the pieces reported at the time-up (a host who confirmed
     * another count in the review: isConfirmedResult())
     */
    public static function confirmedResultOf(OnlineEntry $onlineEntry, CompetitionRound $round, DateTimeImmutable $at): RoundEntryResult
    {
        if ($onlineEntry->confirmedMomentMs === null) {
            $pieces = $onlineEntry->reportedPieces === null
                ? null
                : OnlineReviewAssessment::piecesPlaced($onlineEntry->reportedMeasure?->value, $onlineEntry->reportedPieces, $round->singlePuzzlePiecesCount());

            return $pieces === null ? RoundEntryResult::none() : RoundEntryResult::unfinished($pieces);
        }

        $startedAtMs = RoundClock::fromRound($round, $at)->startedAtMs;

        return $startedAtMs === null ? RoundEntryResult::none() : RoundEntryResult::finished(intdiv($onlineEntry->confirmedMomentMs - $startedAtMs, 1000));
    }

    /**
     * The official result is the one the online timing confirmed - by itself, or by a host in the review - and not a value
     * typed at the results desk
     */
    public static function isConfirmedResult(CompetitionParticipantRound|CompetitionTeam $officialEntry, null|OnlineEntry $onlineEntry, CompetitionRound $round, DateTimeImmutable $now): bool
    {
        // Nobody entered it: the automatic confirmation
        if ($officialEntry->resultEnteredBy === null) {
            return true;
        }

        if ($onlineEntry === null || $onlineEntry->reviewStatus !== OnlineReviewStatus::Confirmed) {
            return false;
        }

        $official = $officialEntry->officialResult();

        if ($official->equals(self::confirmedResultOf($onlineEntry, $round, $now))) {
            return true;
        }

        // The pieces a host counted in the review are kept nowhere else - written by that confirmation, not after it
        return $onlineEntry->autoConfirmedAt === null
            && $onlineEntry->confirmedMomentMs === null
            && $official->isUnfinished()
            && $officialEntry->resultEnteredAt !== null
            && $onlineEntry->reviewedAt !== null
            && $officialEntry->resultEnteredAt->getTimestamp() <= $onlineEntry->reviewedAt->getTimestamp();
    }

    /**
     * The profile follows the official result after the commit (venue-parts.md §1 "The result goes to the profile")
     */
    private function queueProfile(CompetitionParticipantRound $entry): void
    {
        $this->messageBus->dispatch(
            new AddOnlineResultToProfile($entry->round->id->toString(), $entry->participant->id->toString()),
            [new DispatchAfterCurrentBusStamp()],
        );
    }

    /**
     * @throws OnlineResultRefused nothing was written
     */
    private function write(
        OnlineRound $onlineRound,
        CompetitionParticipantRound|CompetitionTeam $officialEntry,
        RoundEntryResult $seenResult,
        RoundEntryResult $result,
        Player $actor,
        bool $automatic,
    ): RecordedRoundResults {
        $round = $onlineRound->round;
        $changes = [
            RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: $officialEntry->entryRef(),
                field: RoundResultField::Result,
                // What the caller saw - never the value read here, which would make a result entered meanwhile look
                // like the one they decided on
                from: $seenResult,
                to: $result,
            ),
        ];

        // The extra time mark next to it (extra-time.md) - in a round with extra time, or to clear one a result had: a
        // round without it writes exactly the one change it always wrote. One group with the result (both or neither)
        if ($result->isRanked() && ($onlineRound->extraMinutes !== null || $officialEntry->resultInExtraTime !== $result->inExtraTime)) {
            $changes[] = RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: $officialEntry->entryRef(),
                field: RoundResultField::ExtraTime,
                from: $officialEntry->resultInExtraTime,
                to: $result->inExtraTime,
            );
        }

        $recorded = ($this->recordRoundResultsHandler)(new RecordRoundResults(
            competitionId: $round->competition->id->toString(),
            roundId: $round->id->toString(),
            actingPlayerId: $actor->id->toString(),
            changes: $changes,
            // The review writes results only
            resultsOnly: true,
            // The automatic confirmation: the puzzler's own tap entered it - the actor only authorises the write
            enteredAutomatically: $automatic,
        ));

        $outcome = $recorded->outcomes[0] ?? throw new \LogicException('The official results write path answers every change.');

        if ($outcome->status === RoundResultChangeStatus::Conflict) {
            throw OnlineResultRefused::conflict(
                $outcome->reason ?? 'changed_meanwhile',
                $outcome->current instanceof RoundEntryResult ? $outcome->current : $officialEntry->officialResult(),
            );
        }

        if ($outcome->status === RoundResultChangeStatus::Rejected) {
            throw OnlineResultRefused::rejectedByOfficialResults($outcome->reason ?? 'invalid_change');
        }

        return $recorded;
    }
}
