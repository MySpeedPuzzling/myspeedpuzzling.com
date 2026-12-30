<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantLinking;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\ParticipantLinkLog;
use SpeedPuzzling\Web\Entity\ParticipantLinkRequest;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Repository\ParticipantLinkLogRepository;
use SpeedPuzzling\Web\Repository\ParticipantLinkRequestRepository;
use SpeedPuzzling\Web\Value\LinkRequestKind;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantLinkAction;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The one link path (docs/features/competitions-management/participant-linking.md §4, D1): every link and unlink of a
 * competition participant to a MySpeedPuzzling account goes through here - it records how (`connected_via`) and writes
 * the append-only participant_link_log. CompetitionParticipant::connect() / confirmLink() / disconnect() are called nowhere else in src/
 * (ParticipantLinkCoverageTest); account deletion is the set-based exception (ParticipantLinksOfDeletedAccount, §11).
 *
 * Requests (§3.3) are written here too - request(), decline(), withdraw(), and link()'s approval / superseding (§4 step 3).
 * So are the notifications of both (§9.2, ParticipantLinkNotifications), in the same transaction.
 *
 * Persist only, called by handlers under CompetitionParticipantsLock. The live push to the open participants sheets
 * (§5.8) is the callers' controllers' (after the commit, ParticipantsSheetLiveUpdates::changedAfterResponse()).
 */
final class ParticipantLinks implements ResetInterface
{
    /**
     * While a batch runs (inBatch()): competition id => its pending requests, read once - a 300-row import or sheet change
     * set reads the requests in one statement, not two per link. Cleared when the batch ends (and between requests in
     * worker mode, reset()).
     *
     * @var array<string, list<ParticipantLinkRequest>>
     */
    private array $batch = [];

    public function __construct(
        private readonly ParticipantLinkLogRepository $logRepository,
        private readonly ParticipantLinkRequestRepository $requestRepository,
        private readonly ParticipantLinkNotifications $notifications,
        private readonly GuestRegistrationRepository $guestRegistrationRepository,
    ) {
    }

    /**
     * Runs `$work` with the event's pending requests read once (ParticipantImportApplier: every link and removal of one
     * import or sheet change set). Under the event's lock, so nobody else adds a request meanwhile; the requests made in
     * the batch are added to it.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function inBatch(string $competitionId, callable $work): mixed
    {
        $competitionId = strtolower($competitionId);
        $outer = isset($this->batch[$competitionId]);

        if ($outer === false) {
            $this->batch[$competitionId] = $this->requestRepository->pendingOfCompetition($competitionId);
        }

        try {
            return $work();
        } finally {
            if ($outer === false) {
                unset($this->batch[$competitionId]);
            }
        }
    }

    public function reset(): void
    {
        $this->batch = [];
    }

    /**
     * Already linked to this player: nothing changes - the link keeps its moment and method (TimeProposalOwnership, P1F)
     * and nothing is logged.
     *
     * Requests (participant-linking.md §4 step 3, D13): the player's pending request for this row is approved by the
     * link - an organiser's link of a claimant is an approval (`claim_approved`), and approving a dispute lets go of the
     * row's current player as "not this person"; everybody else's pending request on the row and the player's own pending
     * request for another row of the event are superseded.
     *
     * Notifications (§9.2, §4 step 4): the claimant hears of the approval when somebody else linked them (the organiser);
     * a claimant whose request on the row was superseded hears the neutral "not confirmed" (R10) - the player's own
     * request for another row goes silently. A link by `organiser` / `import` that is no approval tells the player
     * "you are on the participant list" with "Not me" - only while the event is publicly visible (a draft's links are
     * never announced, §11), and never for an unchanged link (R12: a re-import, or the import matching the player's own
     * row - both return above).
     */
    public function link(
        CompetitionParticipant $participant,
        Player $player,
        ParticipantLinkMethod $via,
        null|Player $by,
        DateTimeImmutable $now,
    ): void {
        if ($participant->isConnectedTo($player)) {
            return;
        }

        $pendingOnRow = $this->pendingOfParticipant($participant);
        $approved = null;

        foreach ($pendingOnRow as $request) {
            if ($request->player->id->equals($player->id)) {
                $approved = $request;
            }
        }

        if ($approved !== null && $via === ParticipantLinkMethod::Organiser) {
            $via = ParticipantLinkMethod::ClaimApproved;
        }

        // A row linked to somebody else is let go of first - recorded as such, the log reads as what happened
        if ($participant->player !== null) {
            $why = $approved !== null && $approved->kind === LinkRequestKind::Dispute && $via === ParticipantLinkMethod::ClaimApproved
                ? ParticipantLinkAction::NotThisPerson
                : ParticipantLinkAction::Unlinked;

            $this->unlink($participant, $why, $by, $now);
        }

        $this->connect($participant, $player, $via, $by, $now);

        $bySomebodyElse = $by === null || $by->id->equals($player->id) === false;

        foreach ($pendingOnRow as $request) {
            if ($request === $approved) {
                $request->approve($by, $now);

                if ($bySomebodyElse) {
                    $this->notifications->approved($request, $now);
                }
            } else {
                $this->supersede($request, $now);
                $this->notifications->declined($request, $now);
            }
        }

        if (
            $approved === null
            && $bySomebodyElse
            && ($via === ParticipantLinkMethod::Organiser || $via === ParticipantLinkMethod::Import)
            && $participant->competition->isPubliclyVisible()
        ) {
            $this->notifications->listedYou($participant, $player, $now);
        }

        foreach ($this->pendingOfPlayer($participant->competition->id->toString(), $player) as $request) {
            if ($request !== $approved) {
                $this->supersede($request, $now);
            }
        }
    }

    /**
     * The organiser says a link nobody but the player vouches for (ParticipantLinkMethod::isConfirmed()) is right: it
     * becomes the organiser's, the player and the moment stay. False when the row is linked to somebody else or nobody by
     * now - nothing changes. A link confirmed already stays as it is. Nobody is notified: for the player nothing changed.
     * Another player's pending request for the row stays with the organiser.
     */
    public function confirm(CompetitionParticipant $participant, Player $player, null|Player $by, DateTimeImmutable $now): bool
    {
        if ($participant->isConnectedTo($player) === false) {
            return false;
        }

        if ($participant->connectedVia?->isConfirmed() !== true) {
            $participant->confirmLink();
            $this->log($participant, $player, ParticipantLinkAction::Confirmed, ParticipantLinkMethod::Organiser, $by, $now);
        }

        return true;
    }

    /**
     * A claim waiting for the organiser (D4) - one pending request per player per event: the player's pending request
     * for another row is superseded by this one, a pending one for this very row is kept (asking twice changes nothing).
     */
    public function request(
        CompetitionParticipant $participant,
        Player $player,
        LinkRequestKind $kind,
        bool $releasesOwnRegistration,
        DateTimeImmutable $now,
    ): ParticipantLinkRequest {
        foreach ($this->pendingOfPlayer($participant->competition->id->toString(), $player) as $request) {
            if ($request->participant === $participant && $request->kind === $kind) {
                return $request;
            }

            $this->supersede($request, $now);
        }

        $request = new ParticipantLinkRequest(
            id: Uuid::uuid7(),
            competition: $participant->competition,
            participant: $participant,
            player: $player,
            kind: $kind,
            playerName: $player->name ?? $player->code,
            playerCode: $player->code,
            releasesOwnRegistration: $releasesOwnRegistration,
            createdAt: $now,
        );

        $this->requestRepository->save($request);
        $competitionId = $participant->competition->id->toString();

        if (isset($this->batch[$competitionId])) {
            $this->batch[$competitionId][] = $request;
        }

        $this->log($participant, $player, ParticipantLinkAction::Requested, null, $player, $now);
        $this->notifications->requested($request, $now);

        return $request;
    }

    /**
     * The organiser's "no" (the sheet's DeclineLinkRequest): a refused pair from now on (D11) - the claimant cannot claim
     * the row again, and three refusals end their claims at the event.
     */
    public function decline(ParticipantLinkRequest $request, null|Player $by, DateTimeImmutable $now): void
    {
        if ($request->isPending() === false) {
            return;
        }

        $request->decline($by, $now);
        $this->log($request->participant, $request->player, ParticipantLinkAction::Declined, null, $by, $now);
        $this->notifications->declined($request, $now);
    }

    public function withdraw(ParticipantLinkRequest $request, DateTimeImmutable $now): void
    {
        if ($request->isPending() === false) {
            return;
        }

        $request->withdraw($now);
        $this->log($request->participant, $request->player, ParticipantLinkAction::Withdrawn, null, $request->player, $now);
    }

    /**
     * A removed participant (§11): its pending requests are nobody's to decide any more - superseded, silently. A restore
     * does not revive them.
     */
    public function participantRemoved(CompetitionParticipant $participant, DateTimeImmutable $now): void
    {
        foreach ($this->pendingOfParticipant($participant) as $request) {
            $this->supersede($request, $now);
        }
    }

    /**
     * @return list<ParticipantLinkRequest>
     */
    private function pendingOfParticipant(CompetitionParticipant $participant): array
    {
        $batch = $this->batch[$participant->competition->id->toString()] ?? null;

        if ($batch === null) {
            return $this->requestRepository->pendingOfParticipant($participant);
        }

        return array_values(array_filter($batch, static fn (ParticipantLinkRequest $request): bool => $request->isPending() && $request->participant === $participant));
    }

    /**
     * @return list<ParticipantLinkRequest>
     */
    private function pendingOfPlayer(string $competitionId, Player $player): array
    {
        $batch = $this->batch[$competitionId] ?? null;

        if ($batch === null) {
            return $this->requestRepository->pendingOfPlayer($competitionId, $player->id->toString());
        }

        return array_values(array_filter($batch, static fn (ParticipantLinkRequest $request): bool => $request->isPending() && $request->player->id->equals($player->id)));
    }

    /**
     * The player's own self-joined row they left (soft-deleted, still carrying their player) comes back with "I'm going":
     * a new link - its moment is now, like the row was made today (CompetitionSelfJoin::takeOwnRow()).
     */
    public function rejoin(CompetitionParticipant $participant, Player $player, DateTimeImmutable $now): void
    {
        $this->connect($participant, $player, ParticipantLinkMethod::SelfJoin, $player, $now);
    }

    /**
     * @param ParticipantLinkAction $why unlinked | not_me | not_this_person | account_deleted
     */
    public function unlink(
        CompetitionParticipant $participant,
        ParticipantLinkAction $why,
        null|Player $by,
        DateTimeImmutable $now,
    ): void {
        $player = $participant->player;

        if ($player === null) {
            return;
        }

        $hadClaimToken = $participant->claimToken !== null;
        $participant->disconnect();

        // A link claimed once is spent. Somebody who registered without an account connects by it from their own page, so they
        // get a new one (registration.md "Without an account")
        if (
            $hadClaimToken
            && $participant->claimToken === null
            && $this->guestRegistrationRepository->findOfParticipant($participant->id->toString()) !== null
        ) {
            $participant->assignClaimToken(OnlineToken::generate());
        }

        $this->log($participant, $player, $why, null, $by, $now);
    }

    /**
     * A claim invitation e-mailed to the person (participant-linking.md §5.5) - no link, so no player on the row; who
     * sent it is the organiser
     */
    public function invitationSent(CompetitionParticipant $participant, null|Player $by, DateTimeImmutable $now): void
    {
        $this->logRepository->save(new ParticipantLinkLog(
            id: Uuid::uuid7(),
            competitionId: $participant->competition->id,
            participantId: $participant->id,
            participantName: $participant->name,
            playerId: null,
            playerName: '',
            action: ParticipantLinkAction::InvitationSent,
            method: null,
            byPlayerId: $by?->id,
            at: $now,
        ));
    }

    /**
     * The organiser took back their yes and the row is as it was before it (ApprovalUndo): only the log is written, as a
     * step of its own. Nobody hears of it - the request waits for the organiser again
     */
    public function wentBack(CompetitionParticipant $participant, null|Player $was, null|Player $by, DateTimeImmutable $now): void
    {
        $is = $participant->player;

        if ($was === $is) {
            return;
        }

        if ($was !== null) {
            $this->log($participant, $was, ParticipantLinkAction::Unlinked, null, $by, $now);
        }

        if ($is !== null) {
            $this->log($participant, $is, ParticipantLinkAction::Linked, $participant->connectedVia, $by, $now);
        }
    }

    private function supersede(ParticipantLinkRequest $request, DateTimeImmutable $now): void
    {
        $request->supersede($now);
        $this->log($request->participant, $request->player, ParticipantLinkAction::Superseded, null, null, $now);
    }

    private function connect(
        CompetitionParticipant $participant,
        Player $player,
        ParticipantLinkMethod $via,
        null|Player $by,
        DateTimeImmutable $now,
    ): void {
        $participant->connect($player, $now, $via);
        $this->log($participant, $player, ParticipantLinkAction::Linked, $via, $by, $now);
    }

    private function log(
        CompetitionParticipant $participant,
        Player $player,
        ParticipantLinkAction $action,
        null|ParticipantLinkMethod $method,
        null|Player $by,
        DateTimeImmutable $now,
    ): void {
        $this->logRepository->save(new ParticipantLinkLog(
            id: Uuid::uuid7(),
            competitionId: $participant->competition->id,
            participantId: $participant->id,
            participantName: $participant->name,
            playerId: $player->id,
            playerName: $player->name ?? $player->code,
            action: $action,
            method: $method,
            byPlayerId: $by?->id,
            at: $now,
        ));
    }
}
