<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\StripeSubscriptionRecord;

readonly final class StripeSubscriptionRecordRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findByStripeSubscriptionId(string $stripeSubscriptionId): null|StripeSubscriptionRecord
    {
        return $this->entityManager->getRepository(StripeSubscriptionRecord::class)->findOneBy(['stripeSubscriptionId' => $stripeSubscriptionId]);
    }

    public function save(StripeSubscriptionRecord $entity): void
    {
        $this->entityManager->persist($entity);
    }
}
