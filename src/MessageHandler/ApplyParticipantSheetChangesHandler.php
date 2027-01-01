<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ParticipantSheetChangeReceipt;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\SheetChangesetIdTaken;
use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetParticipantsSheetVersion;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\ParticipantSheetChangeReceiptRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\AppliedParticipantSheetChanges;
use SpeedPuzzling\Web\Results\SheetChangeOutcome;
use SpeedPuzzling\Web\Results\SheetGroupOutcome;
use SpeedPuzzling\Web\Results\SheetWarning;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportApplier;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantImportOperations;
use SpeedPuzzling\Web\Services\ParticipantsSheet\Plan\SheetPlan;
use SpeedPuzzling\Web\Services\ParticipantsSheet\SheetChangesPlanner;
use SpeedPuzzling\Web\Services\ParticipantsSheet\Undo\ApprovalUndo;
use SpeedPuzzling\Web\Services\ParticipantsSheet\Undo\ApprovalUndoOutcome;
use SpeedPuzzling\Web\Services\WholeTeamRounds;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\SheetChangeStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Plans the whole change set first - read only, inside the transaction the middleware opened and under the event's
 * lock (SerializedByLock) - and only then writes the net difference through the import's applier, so a refused group
 * never leaves anything behind and nothing changes before everything is checked (the rolled-back-handler rule).
 *
 * A change set id seen before is answered from its receipt (ParticipantSheetChangeReceipt) and never applied again - a
 * resend whose answer got lost cannot bring back a value corrected since; an id of another event's change set is
 * refused (409). Every change set that is not a dry run leaves a receipt, whatever its groups did.
 *
 * `versionBefore` is the sheet's version under the lock before the plan, `versionAfter` the version after the write -
 * read after an explicit flush, still in the transaction and under the lock, so it is exactly this write's result.
 *
 * Taking an approved link request back is not planned from the change alone: ApprovalUndo brings back what the approval
 * wrote, from the receipt of its change set.
 *
 * The receipt is also the change trail: who sent the change set and its groups as received, kept 90 days with it.
 */
#[AsMessageHandler]
readonly final class ApplyParticipantSheetChangesHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionRoundRepository $roundRepository,
        private ParticipantSheetChangeReceiptRepository $receiptRepository,
        private PlayerRepository $playerRepository,
        private GetParticipantsSheetVersion $getVersion,
        private SheetChangesPlanner $planner,
        private ParticipantImportApplier $applier,
        private ApprovalUndo $approvalUndo,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private OnlinePersonalLinks $onlinePersonalLinks,
        private MessageBusInterface $messageBus,
        private WholeTeamRounds $wholeTeamRounds,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws SheetChangesetIdTaken the id belongs to a change set of another event - nothing changed
     * @throws ParticipantImportPreviewStale something the plan names vanished outside the event's lock - nothing changed
     * @throws WholeTeamsRegistered a team size changed while pairs or teams are registered as a whole - nothing changed
     */
    public function __invoke(ApplyParticipantSheetChanges $message): AppliedParticipantSheetChanges
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $competitionId = $competition->id->toString();

        $changesetId = $message->changesetId;

        if ($message->dryRun === false) {
            if ($changesetId === null) {
                throw new \InvalidArgumentException('A change set that is not a dry run needs its id.');
            }

            $receipt = $this->receiptRepository->find($changesetId);

            if ($receipt !== null) {
                if ($receipt->competition->id->equals($competition->id) === false) {
                    throw new SheetChangesetIdTaken();
                }

                return AppliedParticipantSheetChanges::fromReceipt($receipt);
            }
        }

        // First, before the plan reads the event - under the lock nobody else writes in between
        $versionBefore = $this->getVersion->ofCompetition($competitionId);
        $actingPlayer = $message->dryRun ? null : $this->actingPlayer($message->actingPlayerId);
        // An approval and its undo come alone (sheet_save_queue.js), so what is noted of one is only its own
        $isAlone = $message->dryRun === false && count($message->groups) === 1;
        $undo = $isAlone ? $this->approvalUndo->takeBack($competition, $message->groups[0], $actingPlayer, $this->clock->now()) : ApprovalUndoOutcome::NotAnApproval;
        $isPlanned = $undo === ApprovalUndoOutcome::NotAnApproval || $undo === ApprovalUndoOutcome::NothingKept;
        $plan = $isPlanned
            ? $this->planner->plan($competitionId, $message->groups, $versionBefore)
            : new SheetPlan([self::answerToUndo($message->groups[0], $undo)], new ParticipantImportOperations(), []);

        if ($message->dryRun) {
            return new AppliedParticipantSheetChanges(
                dryRun: true,
                replayed: false,
                versionBefore: $versionBefore,
                versionAfter: $versionBefore,
                groups: $plan->groups,
            );
        }

        foreach ($plan->teamSizes as $roundId => $teamSize) {
            $round = $this->roundRepository->get($roundId);
            $this->wholeTeamRounds->assertTeamMayChange($round, $round->category, $teamSize);
        }

        $groups = $undo === ApprovalUndoOutcome::NothingKept ? array_map(self::withPlaceNotMovedBack(...), $plan->groups) : $plan->groups;
        $approval = $isAlone ? array_first($plan->approvals) : null;
        $approvalBefore = $approval !== null ? $this->approvalUndo->noteBefore($competition, $approval) : null;
        $changes = $plan->operations->isEmpty() === false || $undo === ApprovalUndoOutcome::TakenBack;

        if ($plan->operations->isEmpty() === false) {
            // The organiser's links (participant-linking.md §4.1)
            $this->applier->applyOperations($competitionId, $plan->operations, ParticipantLinkMethod::Organiser, $actingPlayer);
        }

        foreach ($plan->teamSizes as $roundId => $teamSize) {
            // Validated by the planner (TEAM_SIZE_MIN..TEAM_SIZE_MAX or null, team rounds of this event only)
            $round = $this->roundRepository->get($roundId);
            $teamSizeBefore = $round->expectedTeamSize();
            $round->changeTeamSize($teamSize);
            $this->wholeTeamRounds->followTeam($round, $teamSizeBefore);
        }

        // The version after this write needs the write in the database - inside the middleware's transaction, still
        // under the lock, so it is exactly what this change set left
        $this->entityManager->flush();

        // Somebody added (or given a spot back) on an event using online timing gets their personal link now - never
        // later as a side effect of a page view (docs/features/online-competitions/README.md §5.4)
        if ($changes && $this->onlinePersonalLinks->giveMissingIfOnlineTimingIsUsed($competition, $this->clock->now()) > 0) {
            $this->entityManager->flush();
        }

        $versionAfter = $this->getVersion->ofCompetition($competitionId);

        if ($changes) {
            // A name, a flag, a result, somebody added, moved or gone: the open online pages read who is who again (venue.md §2.7)
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
        }

        $applied = new AppliedParticipantSheetChanges(
            dryRun: false,
            replayed: false,
            versionBefore: $versionBefore,
            versionAfter: $versionAfter,
            groups: $groups,
        );
        $keptApproval = $approvalBefore !== null ? $this->approvalUndo->keep($competition, $approvalBefore) : null;

        $this->receiptRepository->save(new ParticipantSheetChangeReceipt(
            id: Uuid::fromString($changesetId),
            competition: $competition,
            receivedAt: $this->clock->now(),
            outcomes: self::withoutPersonalValues($applied, $message->groups)->outcomes(),
            versionBefore: $versionBefore,
            versionAfter: $versionAfter,
            actingPlayer: $actingPlayer,
            // `approval` only of a group that came alone: null = there was none
            changes: array_map(static fn (SheetChangeGroup $group): array => [...$group->toArray(), ...($isAlone ? ['approval' => $keptApproval] : [])], $message->groups),
        ));

        return $applied;
    }

    private static function answerToUndo(SheetChangeGroup $group, ApprovalUndoOutcome $undo): SheetGroupOutcome
    {
        $change = $group->changes[0];
        $isDone = $undo === ApprovalUndoOutcome::TakenBack;
        $status = $isDone ? SheetChangeStatus::Applied : SheetChangeStatus::Conflict;

        return new SheetGroupOutcome($group->id, $status, [
            new SheetChangeOutcome(0, $status, $isDone ? null : 'changed_meanwhile', $isDone ? $change->to : $change->from),
        ]);
    }

    private static function withPlaceNotMovedBack(SheetGroupOutcome $group): SheetGroupOutcome
    {
        return $group->status === SheetChangeStatus::Applied ? $group->withWarning(new SheetWarning(SheetWarning::PLACE_NOT_MOVED_BACK)) : $group;
    }

    /**
     * SheetChange::forReceipt() of the answer: a page that lost it reads the sheet again anyway, its version has moved
     *
     * @param list<SheetChangeGroup> $groups
     */
    private static function withoutPersonalValues(AppliedParticipantSheetChanges $applied, array $groups): AppliedParticipantSheetChanges
    {
        $changes = array_column($groups, 'changes', 'id');

        return new AppliedParticipantSheetChanges(
            dryRun: $applied->dryRun,
            replayed: $applied->replayed,
            versionBefore: $applied->versionBefore,
            versionAfter: $applied->versionAfter,
            groups: array_map(static fn (SheetGroupOutcome $group): SheetGroupOutcome => $group->withChanges(array_map(
                static fn (SheetChangeOutcome $outcome): SheetChangeOutcome => ($changes[$group->id][$outcome->index] ?? null)?->isPersonal() === true ? $outcome->withoutValue() : $outcome,
                $group->changes,
            )), $applied->groups),
        );
    }

    /**
     * The organiser who sent the change set - an account deleted meanwhile leaves the trail without a name (the receipt
     * would lose it with the account anyway).
     */
    private function actingPlayer(string $playerId): null|Player
    {
        try {
            return $this->playerRepository->get($playerId);
        } catch (PlayerNotFound) {
            return null;
        }
    }
}
