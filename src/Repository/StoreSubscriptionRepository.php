<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Entity\VoucherClaim;
use SpeedPuzzling\Web\Exceptions\StoreSubscriptionNotFound;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

readonly class StoreSubscriptionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws StoreSubscriptionNotFound
     */
    public function get(string $id): StoreSubscription
    {
        if (!Uuid::isValid($id)) {
            throw new StoreSubscriptionNotFound();
        }

        $subscription = $this->entityManager->find(StoreSubscription::class, $id);

        if ($subscription === null) {
            throw new StoreSubscriptionNotFound();
        }

        return $subscription;
    }

    /**
     * Read again from the database even when already loaded - another writer (a Stripe handler holding the membership
     * lock) may have changed it since.
     */
    public function findByStoreKey(StoreKind $store, string $storeKey): null|StoreSubscription
    {
        /** @var null|StoreSubscription $subscription */
        $subscription = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(StoreSubscription::class, 's')
            ->where('s.store = :store')
            ->andWhere('s.storeKey = :storeKey')
            ->setParameter('store', $store->value)
            ->setParameter('storeKey', $storeKey)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $subscription;
    }

    /**
     * The player's store subscriptions that are still paid for or retried, the one running longest first - the
     * candidates of a writer handover (MembershipBillingWriter). No refresh on purpose: a row the caller already
     * changed in memory (the writer that just ended, a replaced token) must keep its unflushed state - the callers
     * check isAliveSource() on the loaded objects again.
     *
     * @return list<StoreSubscription>
     */
    public function findAliveOfPlayer(string $playerId): array
    {
        if (!Uuid::isValid($playerId)) {
            return [];
        }

        /** @var list<StoreSubscription> $subscriptions */
        $subscriptions = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(StoreSubscription::class, 's')
            ->where('s.player = :playerId')
            ->andWhere('s.state IN (:states)')
            ->setParameter('playerId', $playerId)
            ->setParameter('states', [
                StoreSubscriptionState::Active->value,
                StoreSubscriptionState::Grace->value,
                StoreSubscriptionState::BillingRetry->value,
            ])
            ->orderBy('s.expiresAt', 'DESC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $subscriptions;
    }

    /**
     * @return list<StoreSubscription>
     */
    public function findOfPlayer(string $playerId): array
    {
        if (!Uuid::isValid($playerId)) {
            return [];
        }

        /** @var list<StoreSubscription> $subscriptions */
        $subscriptions = $this->entityManager->getRepository(StoreSubscription::class)->findBy(['player' => $playerId]);

        return $subscriptions;
    }

    /**
     * The voucher claim an earlier subscription of this player had, for this discount or for any
     */
    public function findDiscountClaimOfPlayer(string $playerId, null|int $percent = null): null|VoucherClaim
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('claim')
            ->from(VoucherClaim::class, 'claim')
            ->join('claim.voucher', 'voucher')
            ->where('claim.player = :playerId')
            ->andWhere('EXISTS (SELECT 1 FROM ' . StoreSubscription::class . ' s WHERE s.discountClaim = claim)')
            ->setParameter('playerId', $playerId)
            ->orderBy('claim.claimedAt', 'DESC')
            ->setMaxResults(1);

        if ($percent !== null) {
            $queryBuilder->andWhere('voucher.percentageDiscount = :percent')->setParameter('percent', $percent);
        }

        /** @var null|VoucherClaim $claim */
        $claim = $queryBuilder->getQuery()->getOneOrNullResult();

        return $claim;
    }

    public function save(StoreSubscription $subscription): void
    {
        $this->entityManager->persist($subscription);
    }
}
