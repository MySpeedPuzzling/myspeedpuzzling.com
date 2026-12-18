<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Exceptions\OnlineVenueNotFound;

/**
 * Online venues (docs/features/online-competitions/venue.md §3) - one per organisation at most
 */
readonly final class OnlineVenueRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws OnlineVenueNotFound
     */
    public function get(string $venueId): OnlineVenue
    {
        if (!Uuid::isValid($venueId)) {
            throw new OnlineVenueNotFound();
        }

        return $this->entityManager->find(OnlineVenue::class, $venueId) ?? throw new OnlineVenueNotFound();
    }

    /**
     * The venue at an address - an address is matched in lower case, anything else of another shape is nobody's
     */
    public function findBySlug(string $slug): null|OnlineVenue
    {
        $slug = strtolower($slug);

        if (OnlineVenue::isValidSlug($slug) === false) {
            return null;
        }

        return $this->entityManager->getRepository(OnlineVenue::class)->findOneBy(['slug' => $slug]);
    }

    public function findOfOrganization(string $organizationId): null|OnlineVenue
    {
        if (!Uuid::isValid($organizationId)) {
            return null;
        }

        return $this->entityManager->getRepository(OnlineVenue::class)->findOneBy(['organization' => strtolower($organizationId)]);
    }

    /**
     * Read the row again - the same request may have loaded it before waiting for the event's lock
     */
    public function refresh(OnlineVenue $venue): void
    {
        $this->entityManager->refresh($venue);
    }

    public function save(OnlineVenue $venue): void
    {
        $this->entityManager->persist($venue);
    }
}
