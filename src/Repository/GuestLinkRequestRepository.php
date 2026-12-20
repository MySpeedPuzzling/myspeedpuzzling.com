<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\GuestLinkRequest;
use SpeedPuzzling\Web\Value\GuestLinkAskedBy;
use SpeedPuzzling\Web\Exceptions\GuestLinkRequestNotFound;

readonly final class GuestLinkRequestRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(GuestLinkRequest $request): void
    {
        $this->entityManager->persist($request);
    }

    /**
     * @throws GuestLinkRequestNotFound
     */
    public function get(string $requestId): GuestLinkRequest
    {
        $request = Uuid::isValid($requestId) ? $this->entityManager->find(GuestLinkRequest::class, $requestId) : null;

        if ($request === null) {
            throw new GuestLinkRequestNotFound();
        }

        return $request;
    }

    /**
     * Asking again replaces the question that is still open - one guest, one open question of the member. A claim the
     * guest sent themselves stays: the member answers it.
     */
    public function removePending(string $requesterId, string $guestKey): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . GuestLinkRequest::class . ' r WHERE r.requester = :requester AND r.guestKey = :guestKey AND r.resolvedAt IS NULL AND r.askedBy = :member',
        )
            ->setParameter('requester', $requesterId)
            ->setParameter('guestKey', $guestKey)
            ->setParameter('member', GuestLinkAskedBy::Member)
            ->execute();
    }

    /**
     * The player claims the same guest again: the open claim is replaced, its notification goes with it (cascade).
     */
    public function removePendingClaim(string $memberId, string $guestKey, string $playerId): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . GuestLinkRequest::class . ' r WHERE r.requester = :member AND r.guestKey = :guestKey AND r.target = :player AND r.resolvedAt IS NULL AND r.askedBy = :guest',
        )
            ->setParameter('member', $memberId)
            ->setParameter('guestKey', $guestKey)
            ->setParameter('player', $playerId)
            ->setParameter('guest', GuestLinkAskedBy::Guest)
            ->execute();
    }

    /**
     * The member said "no" to the player's claim of this guest - the player cannot claim it again. (The player's own
     * "no" to the member's question is no reason: they may claim it later.)
     */
    public function claimWasDeclined(string $memberId, string $guestKey, string $playerId): bool
    {
        return $this->entityManager->createQuery(
            'SELECT COUNT(r.id) FROM ' . GuestLinkRequest::class . ' r WHERE r.requester = :member AND r.guestKey = :guestKey AND r.target = :player AND r.accepted = false AND r.askedBy = :guest',
        )
            ->setParameter('member', $memberId)
            ->setParameter('guestKey', $guestKey)
            ->setParameter('player', $playerId)
            ->setParameter('guest', GuestLinkAskedBy::Guest)
            ->getSingleScalarResult() > 0;
    }

    /**
     * The member's own open question to the player about this guest - the player answers it instead of claiming.
     */
    public function openQuestionOfMember(string $memberId, string $guestKey, string $playerId): null|GuestLinkRequest
    {
        /** @var null|GuestLinkRequest $request */
        $request = $this->entityManager->createQuery(
            'SELECT r FROM ' . GuestLinkRequest::class . ' r WHERE r.requester = :member AND r.guestKey = :guestKey AND r.target = :player AND r.resolvedAt IS NULL AND r.askedBy = :memberAsked',
        )
            ->setParameter('member', $memberId)
            ->setParameter('guestKey', $guestKey)
            ->setParameter('player', $playerId)
            ->setParameter('memberAsked', GuestLinkAskedBy::Member)
            ->setMaxResults(1)
            ->getOneOrNullResult();

        return $request;
    }

    /**
     * The guest is somebody now: every other open question about them, either way, is about nobody - removed with
     * its notification (cascade), like a question replaced by a new one.
     */
    public function closeOtherOpen(GuestLinkRequest $answered): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . GuestLinkRequest::class . ' r WHERE r.requester = :member AND r.guestKey = :guestKey AND r.resolvedAt IS NULL AND r.id <> :id',
        )
            ->setParameter('member', $answered->requester->id->toString())
            ->setParameter('guestKey', $answered->guestKey)
            ->setParameter('id', $answered->id->toString())
            ->execute();
    }

    public function countPendingClaimsOf(string $playerId): int
    {
        return (int) $this->entityManager->createQuery(
            'SELECT COUNT(r.id) FROM ' . GuestLinkRequest::class . ' r WHERE r.target = :player AND r.resolvedAt IS NULL AND r.askedBy = :guest',
        )
            ->setParameter('player', $playerId)
            ->setParameter('guest', GuestLinkAskedBy::Guest)
            ->getSingleScalarResult();
    }
}
