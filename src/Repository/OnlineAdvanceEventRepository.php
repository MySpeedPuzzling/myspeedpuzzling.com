<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceEvent;
use SpeedPuzzling\Web\Value\OnlineEventType;

/**
 * What the pages of solves recorded in advance did (docs/features/online-competitions/venue-parts.md §7) - never among the
 * events of a live round (OnlineEntryEventRepository)
 */
readonly final class OnlineAdvanceEventRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $eventId): null|OnlineAdvanceEvent
    {
        return Uuid::isValid($eventId) ? $this->entityManager->find(OnlineAdvanceEvent::class, strtolower($eventId)) : null;
    }

    /**
     * @return list<OnlineAdvanceEvent> in the order they happened
     */
    public function ofRun(string $runId): array
    {
        if (!Uuid::isValid($runId)) {
            return [];
        }

        return $this->entityManager->getRepository(OnlineAdvanceEvent::class)->findBy(
            ['run' => strtolower($runId)],
            ['clientMs' => 'ASC', 'receivedAtMs' => 'ASC', 'id' => 'ASC'],
        );
    }

    /**
     * "I agree that the pictures of my table are recorded" - given for this run
     */
    public function hasConsent(string $runId): bool
    {
        return $this->entityManager->getRepository(OnlineAdvanceEvent::class)->count(['run' => strtolower($runId), 'type' => OnlineEventType::ConsentGiven]) > 0;
    }

    public function countOfRun(string $runId): int
    {
        return $this->entityManager->getRepository(OnlineAdvanceEvent::class)->count(['run' => strtolower($runId)]);
    }

    public function save(OnlineAdvanceEvent $event): void
    {
        $this->entityManager->persist($event);
    }
}
