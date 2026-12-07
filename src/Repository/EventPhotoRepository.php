<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventPhoto;
use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Value\EventPhotoKind;

/**
 * Write side of photos uploaded to events (docs/features/galleries.md §2.2). Removing a row never removes its object:
 * the caller dispatches DeleteEventPhotoFiles, which runs once the removal committed.
 */
readonly final class EventPhotoRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws EventPhotoNotFound
     */
    public function get(string $photoId): EventPhoto
    {
        if (Uuid::isValid($photoId) === false) {
            throw new EventPhotoNotFound();
        }

        return $this->entityManager->find(EventPhoto::class, $photoId) ?? throw new EventPhotoNotFound();
    }

    /**
     * The stored paths of every photo of an event - read before the event goes (its rows cascade)
     *
     * @return list<string>
     */
    public function pathsOfCompetition(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        /** @var list<string> $paths */
        $paths = $this->entityManager->createQueryBuilder()
            ->select('photo.path')
            ->from(EventPhoto::class, 'photo')
            ->where('photo.competition = :competition')
            ->setParameter('competition', $competitionId)
            ->getQuery()
            ->getSingleColumnResult();

        return $paths;
    }

    /**
     * The stored paths of a player's community uploads, every event
     *
     * @return list<string>
     */
    public function communityPathsOf(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        /** @var list<string> $paths */
        $paths = $this->entityManager->createQueryBuilder()
            ->select('photo.path')
            ->from(EventPhoto::class, 'photo')
            ->where('photo.communityUploader = :player')
            ->andWhere('photo.kind = :community')
            ->setParameter('player', $playerId)
            ->setParameter('community', EventPhotoKind::Community)
            ->getQuery()
            ->getSingleColumnResult();

        return $paths;
    }

    public function save(EventPhoto $photo): void
    {
        $this->entityManager->persist($photo);
    }

    public function delete(EventPhoto $photo): void
    {
        $this->entityManager->remove($photo);
    }
}
