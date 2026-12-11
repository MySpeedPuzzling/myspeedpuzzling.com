<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;

readonly class MembershipRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws MembershipNotFound
     */
    public function get(string $membershipId): Membership
    {
        if (!Uuid::isValid($membershipId)) {
            throw new MembershipNotFound();
        }

        $membership = $this->entityManager->find(Membership::class, $membershipId);

        if ($membership === null) {
            throw new MembershipNotFound();
        }

        return $membership;
    }

    /**
     * @throws MembershipNotFound
     */
    public function getByPlayerId(string $playerId): Membership
    {
        if (!Uuid::isValid($playerId)) {
            throw new MembershipNotFound();
        }

        $queryBuilder = $this->entityManager->createQueryBuilder();

        try {
            $membership = $queryBuilder->select('membership')
                ->from(Membership::class, 'membership')
                ->where('membership.player = :playerId')
                ->setParameter('playerId', $playerId)
                ->getQuery()
                ->getSingleResult();

            assert($membership instanceof Membership);
            return $membership;
        } catch (NoResultException) {
            throw new MembershipNotFound();
        }
    }

    /**
     * @throws MembershipNotFound
     */
    public function getByStripeSubscriptionId(string $subscriptionId): Membership
    {
        $queryBuilder = $this->entityManager->createQueryBuilder();

        try {
            $membership = $queryBuilder->select('membership')
                ->from(Membership::class, 'membership')
                ->where('membership.stripeSubscriptionId = :subscriptionId')
                ->setParameter('subscriptionId', $subscriptionId)
                ->getQuery()
                ->getSingleResult();

            assert($membership instanceof Membership);
            return $membership;
        } catch (NoResultException) {
            throw new MembershipNotFound();
        }
    }

    /**
     * The player's membership read again with its row locked until the transaction ends - every writer of the
     * subscription columns (the Stripe handlers and RecordStoreSubscriptionState) takes this lock first, so a second
     * writer waits and then sees the committed state (H §12.4). Null when the player has no membership row yet: then
     * the unique `player_id` index is the backstop - a second concurrent creation fails and its message is retried.
     */
    public function findByPlayerIdForUpdate(string $playerId): null|Membership
    {
        if (!Uuid::isValid($playerId)) {
            return null;
        }

        /** @var null|Membership $membership */
        $membership = $this->entityManager->createQueryBuilder()
            ->select('membership')
            ->from(Membership::class, 'membership')
            ->where('membership.player = :playerId')
            ->setParameter('playerId', $playerId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $membership;
    }

    /**
     * Locks a membership already loaded and reads it again (see findByPlayerIdForUpdate()). Call it before changing
     * anything on the entity - the refresh drops unsaved changes.
     */
    public function lockForUpdate(Membership $membership): void
    {
        $this->entityManager->refresh($membership, LockMode::PESSIMISTIC_WRITE);
    }

    public function save(Membership $membership): void
    {
        $this->entityManager->persist($membership);
    }

    /**
     * Every membership that made its player a member at some moment of [$from, $to) - the rule of activeMembership
     * (GREATEST(COALESCE(ends_at, billing_period_ends_at), granted_until) > now) asked for a period instead of a moment
     *
     * @return list<Membership>
     */
    public function activeDuring(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        /** @var list<Membership> $memberships */
        $memberships = $this->entityManager->createQueryBuilder()
            ->select('membership')
            ->from(Membership::class, 'membership')
            ->where('membership.createdAt < :to')
            ->andWhere('membership.endsAt > :from OR (membership.endsAt IS NULL AND membership.billingPeriodEndsAt > :from) OR membership.grantedUntil > :from')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getResult();

        return $memberships;
    }
}
