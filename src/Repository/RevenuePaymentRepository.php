<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\RevenuePayment;
use SpeedPuzzling\Web\Value\Revenue\RevenueSource;

readonly final class RevenuePaymentRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findByExternalId(string $externalId): null|RevenuePayment
    {
        return $this->entityManager->getRepository(RevenuePayment::class)->findOneBy(['externalId' => $externalId]);
    }

    /**
     * The money-in row of a Stripe charge or a store payment - what a refund or dispute of it returns
     */
    public function findPaymentOfCharge(string $chargeRef): null|RevenuePayment
    {
        foreach ($this->entityManager->getRepository(RevenuePayment::class)->findBy(['chargeRef' => $chargeRef]) as $payment) {
            if ($payment->kind->isMoneyBack() === false) {
                return $payment;
            }
        }

        return $this->findByExternalId($chargeRef);
    }

    public function subscriptionHasPayment(string $subscriptionRef): bool
    {
        foreach ($this->entityManager->getRepository(RevenuePayment::class)->findBy(['subscriptionRef' => $subscriptionRef]) as $payment) {
            if ($payment->kind->isMoneyBack() === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every payment and refund of the App Store and Google Play
     *
     * @return list<RevenuePayment>
     */
    public function findOfStores(): array
    {
        return $this->entityManager->getRepository(RevenuePayment::class)->findBy(['source' => [RevenueSource::AppStore, RevenueSource::GooglePlay]], ['paidAt' => 'ASC']);
    }

    public function save(RevenuePayment $entity): void
    {
        $this->entityManager->persist($entity);
    }
}
