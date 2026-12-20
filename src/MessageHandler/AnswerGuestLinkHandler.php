<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\GuestLinkAskedBy;
use SpeedPuzzling\Web\Services\GuestClaimDoubles;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Exceptions\GuestLinkRequestNotFound;
use SpeedPuzzling\Web\Message\AnswerGuestLink;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecalculateXpForPlayer;
use SpeedPuzzling\Web\Repository\GuestLinkRequestRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Services\PuzzlingTeamMemberConversion;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class AnswerGuestLinkHandler
{
    public function __construct(
        private GuestLinkRequestRepository $guestLinkRequestRepository,
        private NotificationRepository $notificationRepository,
        private PuzzlingTeamMemberConversion $conversion,
        private GuestClaimDoubles $guestClaimDoubles,
        private Connection $connection,
        private GetUserBlocks $getUserBlocks,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws GuestLinkRequestNotFound also when it is somebody else's question, the asker's own, or already answered
     */
    public function __invoke(AnswerGuestLink $message): void
    {
        $request = $this->guestLinkRequestRepository->get($message->requestId);

        // Only whoever was asked may answer - never whoever asked (docs/features/pairs-and-teams/guest-claims.md) -
        // and only once
        if ($request->answerer()->id->toString() !== $message->playerId || $request->isPending() === false) {
            throw new GuestLinkRequestNotFound();
        }

        $memberId = $request->requester->id->toString();
        $playerId = $request->target->id->toString();

        // A block since the question: it is gone for both (the page and the notification are), a kept address included
        if ($this->getUserBlocks->blockedEitherWay($memberId, [$playerId]) !== []) {
            throw new GuestLinkRequestNotFound();
        }

        if ($message->accept === false) {
            $request->resolve(false, $this->clock->now());

            return;
        }

        // Another question about the same guest was said yes to first: this guest is somebody already
        if ($this->guestStillThere($memberId, $request->guestKey) === false) {
            throw new GuestLinkRequestNotFound();
        }

        // Everything read before the first change: which of the player's own copies go - the ones the answer page
        // listed (a claim: only those there when the player asked)
        $plannedRemovals = $this->guestClaimDoubles->planFor($request);

        $request->resolve(true, $this->clock->now());

        // Any other open question about this guest - to somebody else, or the other way round - has no guest any more
        $this->guestLinkRequestRepository->closeOtherOpen($request);

        $changedTeams = $this->conversion->guestToPlayer($memberId, $request->guestKey, $playerId);

        $removedCopies = $this->guestClaimDoubles->remove($plannedRemovals);

        // Those pair/team results are the player's own now: they earn XP and count towards achievements
        // (docs/features/xp-levels/README.md) - the conversion rewrites the group snapshots by SQL, nothing else sees it
        if ($changedTeams > 0 || $removedCopies > 0) {
            $this->messageBus->dispatch(new RecalculateXpForPlayer($playerId));
            $this->messageBus->dispatch(new RecalculateBadgesForPlayer($playerId));
        }

        $this->notificationRepository->save(new Notification(
            Uuid::uuid7(),
            $request->asker(),
            $request->askedBy === GuestLinkAskedBy::Guest ? NotificationType::GuestClaimAccepted : NotificationType::GuestLinkAccepted,
            $this->clock->now(),
            actorPlayer: $request->answerer(),
            targetGuestLinkRequest: $request,
        ));
    }

    private function guestStillThere(string $memberId, string $guestKey): bool
    {
        return $this->connection->fetchOne(
            <<<SQL
SELECT 1
FROM puzzling_team_member guest
INNER JOIN puzzling_team_member member ON member.team_id = guest.team_id AND member.player_id = :memberId
WHERE guest.member_key = :guestKey AND guest.player_id IS NULL
LIMIT 1
SQL,
            ['memberId' => $memberId, 'guestKey' => $guestKey],
        ) !== false;
    }
}
