<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineResultRefused;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Message\ConfirmOnlineResult;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\ConfirmedOnlineResult;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultConfirmation;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The reviewer confirms a participant's online result (docs/features/online-competitions/README.md §5.9) - the
 * decision on the online entry and the official result, in ONE transaction under the event's participants lock (the
 * message is SerializedByLock with CompetitionParticipantsLock):
 *
 * 1. Everything is checked first, nothing is written yet: the round uses online timing and is the authorised event's,
 *    the participant is entered in it and their phone made contact (an entry without an online entry has no evidence -
 *    its result goes through the results desk), exactly one of a moment and pieces, the round has started. A finish
 *    moment must lie between the round's start and its end and be a moment the phone recorded
 *    (GetOnlineEntryRecordedMoments - "the review only chooses between recorded moments", README §1 P2); its official
 *    time is floor((moment − start) / 1000) seconds. A detected moment (source `detection`) only in a round whose
 *    detection is not `shadow` (stream P2F: there the detection is never shown - to the participant or the reviewer;
 *    the Finished tap is the official moment). Unfinished: the pieces placed, the reviewer's own count (from the
 *    participant's report and the end photo).
 * 2. The official result goes through the one write path - RecordRoundResultsHandler, called directly (same
 *    transaction, same lock, no second dispatch) with one change: a new UUIDv7, `participant_round:<id>`, `result`,
 *    `from` = the result the reviewer saw (`seenResult` - what the review's detail showed when they decided), `to` =
 *    {"seconds": n} or {"piecesPlaced": n}, acting player = the reviewer. Its own three-way check decides: the entry
 *    holds `to` already - unchanged; it holds what the reviewer saw - applied; it holds anything else (the results desk
 *    or another reviewer entered a result meanwhile) - `conflict`, never overwritten: OnlineResultRefused 409 with the
 *    current result, the reviewer decides again. Its planning writes nothing when it refuses, so a refusal (`conflict`
 *    409, `rejected` 422) leaves no change behind in the entity manager either.
 * 3. Only then the online entry takes the decision (OnlineEntry::confirm()): the moment, its source, the reviewer, the
 *    time. Confirming the very same decision again (an unchanged result, the same moment and source) writes nothing.
 *
 * The checks and the writes are OnlineResultConfirmation's - shared with the automatic confirmation (join-link.md §3.2).
 *
 * A pair/team round (join-link.md §3.3): any member's participant id names the team - the team's one online entry (on
 * its captain's row, OnlineEntryHolder) takes the decision, and the official result is the team's (`team:<id>`,
 * OnlineResultConfirmation::entryOf() - the one place choosing the round entry written to).
 *
 * The controller tells the other open pages after the dispatch returned (OfficialResultsLiveUpdates::entriesChanged()).
 */
#[AsMessageHandler]
readonly final class ConfirmOnlineResultHandler
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private PlayerRepository $playerRepository,
        private OnlineResultConfirmation $onlineResultConfirmation,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineRoundNotFound the round does not use online timing, or it is another event's
     * @throws OnlineResultRefused nothing was written
     */
    public function __invoke(ConfirmOnlineResult $message): ConfirmedOnlineResult
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new OnlineRoundNotFound();
        }

        $round = $onlineRound->round;
        $entry = $this->participantRoundRepository->findOfParticipantInRound($message->participantId, $round->id->toString())
            ?? throw OnlineResultRefused::rejectedByOfficialResults('entry_not_found');
        // A pair/team round: the team's one online entry, on its captain's row (join-link.md §3.3)
        $holder = OnlineEntryHolder::rowOf($entry);
        $onlineEntry = ($holder === null ? null : $this->onlineEntryRepository->ofEntry($holder->id->toString()))
            ?? throw OnlineResultRefused::because(OnlineResultRefused::NOT_CONNECTED);
        $reviewer = $this->playerRepository->get($message->actingPlayerId);
        $now = $this->clock->now();

        $decision = $this->onlineResultConfirmation->decide($onlineRound, $onlineEntry, $message->momentMs, $message->source, $message->pieces, $now);

        return $this->onlineResultConfirmation->record(
            onlineRound: $onlineRound,
            entry: $entry,
            onlineEntry: $onlineEntry,
            decision: $decision,
            seenResult: $message->seenResult,
            actor: $reviewer,
            reviewer: $reviewer,
            now: $now,
        );
    }
}
