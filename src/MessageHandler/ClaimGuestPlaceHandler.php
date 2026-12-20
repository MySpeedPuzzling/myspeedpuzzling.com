<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\GuestLinkRequest;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Exceptions\GuestLinkNotPossible;
use SpeedPuzzling\Web\Message\ClaimGuestPlace;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\GuestLinkRequestRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\GuestLinkAskedBy;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The guest's side of GuestLinkRequest (docs/features/pairs-and-teams/guest-claims.md): the member is asked by a
 * notification (and its push), nothing changes until they answer.
 */
#[AsMessageHandler]
readonly final class ClaimGuestPlaceHandler
{
    /** Claims waiting at once per player - enough for a whole history, not for asking everybody */
    public const int MAX_PENDING = 20;

    public function __construct(
        private PlayerRepository $playerRepository,
        private GuestLinkRequestRepository $guestLinkRequestRepository,
        private NotificationRepository $notificationRepository,
        private GetUserBlocks $getUserBlocks,
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GuestLinkNotPossible
     */
    public function __invoke(ClaimGuestPlace $message): void
    {
        if (Uuid::isValid($message->memberPlayerId) === false || strtolower($message->memberPlayerId) === strtolower($message->playerId)) {
            throw new GuestLinkNotPossible();
        }

        $player = $this->playerRepository->get($message->playerId);
        $member = $this->playerRepository->get($message->memberPlayerId);

        // The guest as the member's own pairs/teams know them, in a team the player is not in already
        $guestName = $this->connection->fetchOne(
            <<<SQL
SELECT guest.guest_name
FROM puzzling_team_member guest
INNER JOIN puzzling_team_member member ON member.team_id = guest.team_id AND member.player_id = :memberId
WHERE guest.member_key = :guestKey AND guest.player_id IS NULL
    AND NOT EXISTS (SELECT 1 FROM puzzling_team_member already WHERE already.team_id = guest.team_id AND already.player_id = :playerId)
LIMIT 1
SQL,
            ['memberId' => $member->id->toString(), 'guestKey' => $message->guestKey, 'playerId' => $player->id->toString()],
        );

        if (is_string($guestName) === false) {
            throw new GuestLinkNotPossible();
        }

        // A block either way, or a "no" to exactly this before: nobody is asked - and the player cannot tell, for them it
        // looks like a question still waiting
        if (
            $this->getUserBlocks->blockedEitherWay($player->id->toString(), [$member->id->toString()]) !== []
            || $this->guestLinkRequestRepository->claimWasDeclined($member->id->toString(), $message->guestKey, $player->id->toString())
        ) {
            return;
        }

        // The member asked the player about this guest already: the player answers that question (the page sends them
        // there) - two questions waiting for each other would never be answered
        if ($this->guestLinkRequestRepository->openQuestionOfMember($member->id->toString(), $message->guestKey, $player->id->toString()) !== null) {
            throw new GuestLinkNotPossible();
        }

        $this->guestLinkRequestRepository->removePendingClaim($member->id->toString(), $message->guestKey, $player->id->toString());

        if ($this->guestLinkRequestRepository->countPendingClaimsOf($player->id->toString()) >= self::MAX_PENDING) {
            throw new GuestLinkNotPossible();
        }

        $request = new GuestLinkRequest(
            $message->requestId,
            $member,
            $player,
            $message->guestKey,
            $guestName,
            $this->clock->now(),
            GuestLinkAskedBy::Guest,
        );
        $this->guestLinkRequestRepository->save($request);

        $this->notificationRepository->save(new Notification(
            Uuid::uuid7(),
            $member,
            NotificationType::GuestClaimRequested,
            $this->clock->now(),
            actorPlayer: $player,
            targetGuestLinkRequest: $request,
        ));
    }
}
