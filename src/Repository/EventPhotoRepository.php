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

    /**
     * How many photos of this kind the event has - every row, also one held for a reveal (the cap counts what is
     * stored). Called under the event's lock (RecordEventPhoto) and as a cheap check before an upload is processed.
     */
    public function countOfKind(string $competitionId, EventPhotoKind $kind): int
    {
        if (Uuid::isValid($competitionId) === false) {
            return 0;
        }

        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(photo.id)')
            ->from(EventPhoto::class, 'photo')
            ->where('photo.competition = :competition')
            ->andWhere('photo.kind = :kind')
            ->setParameter('competition', $competitionId)
            ->setParameter('kind', $kind)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    /**
     * How many Community photos the player uploaded to the event - every row, also a hidden, held or removed one (the cap
     * counts what is stored: deleting is the way to make room, docs/features/galleries.md §2.4)
     */
    public function countCommunityFrom(string $competitionId, string $playerId): int
    {
        if (Uuid::isValid($competitionId) === false || Uuid::isValid($playerId) === false) {
            return 0;
        }

        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(photo.id)')
            ->from(EventPhoto::class, 'photo')
            ->where('photo.competition = :competition')
            ->andWhere('photo.communityUploader = :player')
            ->andWhere('photo.kind = :community')
            ->setParameter('competition', $competitionId)
            ->setParameter('player', $playerId)
            ->setParameter('community', EventPhotoKind::Community)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    /**
     * Whether the player uploaded a Community photo to the event before - they confirmed "I may publish these photos"
     * then, and are not asked again (docs/features/galleries.md §4.4)
     */
    public function hasCommunityFrom(string $competitionId, string $playerId): bool
    {
        return $this->countCommunityFrom($competitionId, $playerId) > 0;
    }

    /**
     * The event's official photos in the team's order (no place yet = last, then by upload)
     *
     * @return list<EventPhoto>
     */
    public function officialOf(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        /** @var list<EventPhoto> $photos */
        $photos = $this->entityManager->createQueryBuilder()
            ->select('photo')
            ->from(EventPhoto::class, 'photo')
            ->where('photo.competition = :competition')
            ->andWhere('photo.kind = :kind')
            ->setParameter('competition', $competitionId)
            ->setParameter('kind', EventPhotoKind::Official)
            ->addOrderBy('CASE WHEN photo.sort IS NULL THEN 1 ELSE 0 END')
            ->addOrderBy('photo.sort')
            ->addOrderBy('photo.createdAt')
            ->addOrderBy('photo.id')
            ->getQuery()
            ->getResult();

        return $photos;
    }

    /**
     * The stored paths of every photo of a series' editions - read before the editions go (their rows cascade)
     *
     * @return list<string>
     */
    public function pathsOfSeries(string $seriesId): array
    {
        if (Uuid::isValid($seriesId) === false) {
            return [];
        }

        /** @var list<string> $paths */
        $paths = $this->entityManager->createQueryBuilder()
            ->select('photo.path')
            ->from(EventPhoto::class, 'photo')
            ->join('photo.competition', 'competition')
            ->where('competition.series = :series')
            ->setParameter('series', $seriesId)
            ->getQuery()
            ->getSingleColumnResult();

        return $paths;
    }

    /**
     * Whether the player added an official photo to the event before - they confirmed "I may publish these photos"
     * then, and are not asked again (docs/features/galleries.md §4.4)
     */
    public function hasOfficialFrom(string $competitionId, string $playerId): bool
    {
        if (Uuid::isValid($competitionId) === false || Uuid::isValid($playerId) === false) {
            return false;
        }

        $found = $this->entityManager->createQueryBuilder()
            ->select('photo.id')
            ->from(EventPhoto::class, 'photo')
            ->where('photo.competition = :competition')
            ->andWhere('photo.officialUploader = :player')
            ->setParameter('competition', $competitionId)
            ->setParameter('player', $playerId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $found !== null;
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
