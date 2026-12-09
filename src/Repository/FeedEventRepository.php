<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\FeedEvent;

readonly final class FeedEventRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findByDedupeKey(string $dedupeKey): null|FeedEvent
    {
        return $this->entityManager->getRepository(FeedEvent::class)->findOneBy(['dedupeKey' => $dedupeKey]);
    }

    public function save(FeedEvent $feedEvent): void
    {
        $this->entityManager->persist($feedEvent);
    }

    public function delete(FeedEvent $feedEvent): void
    {
        $this->entityManager->remove($feedEvent);
    }
}
