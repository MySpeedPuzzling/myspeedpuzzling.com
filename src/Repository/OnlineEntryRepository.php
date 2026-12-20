<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Exceptions\OnlineEntryNotFound;

readonly final class OnlineEntryRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws OnlineEntryNotFound
     */
    public function get(string $onlineEntryId): OnlineEntry
    {
        if (!Uuid::isValid($onlineEntryId)) {
            throw new OnlineEntryNotFound();
        }

        $onlineEntry = $this->entityManager->find(OnlineEntry::class, $onlineEntryId);

        return $onlineEntry ?? throw new OnlineEntryNotFound();
    }

    /**
     * The online state of a round entry (a CompetitionParticipantRound id) - null until the participant's phone made
     * its first contact.
     */
    public function ofEntry(string $entryId): null|OnlineEntry
    {
        if (!Uuid::isValid($entryId)) {
            return null;
        }

        /** @var null|OnlineEntry $onlineEntry */
        $onlineEntry = $this->entityManager->createQueryBuilder()
            ->select('online_entry')
            ->from(OnlineEntry::class, 'online_entry')
            ->where('online_entry.entry = :entryId')
            ->setParameter('entryId', $entryId)
            ->getQuery()
            ->getOneOrNullResult();

        return $onlineEntry;
    }

    /**
     * When the phones of these round entries (CompetitionParticipantRound ids) said "I'm ready" - only those that did
     *
     * @param list<string> $entryIds
     * @return array<string, DateTimeImmutable> by round entry id (lowercase)
     */
    public function readyAtOfEntries(array $entryIds): array
    {
        $entryIds = array_values(array_filter($entryIds, Uuid::isValid(...)));

        if ($entryIds === []) {
            return [];
        }

        /** @var list<array{entryId: string, readyAt: DateTimeImmutable}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(online_entry.entry) AS entryId', 'online_entry.readyAt AS readyAt')
            ->from(OnlineEntry::class, 'online_entry')
            ->where('online_entry.entry IN (:entryIds)')
            ->andWhere('online_entry.readyAt IS NOT NULL')
            ->setParameter('entryIds', $entryIds)
            ->getQuery()
            ->getResult();

        $readyAt = [];

        foreach ($rows as $row) {
            $readyAt[strtolower($row['entryId'])] = $row['readyAt'];
        }

        return $readyAt;
    }

    /**
     * Every online entry of a round (its participants whose phone made contact)
     *
     * @return list<OnlineEntry>
     */
    public function ofRound(string $roundId): array
    {
        if (!Uuid::isValid($roundId)) {
            return [];
        }

        /** @var list<OnlineEntry> $onlineEntries */
        $onlineEntries = $this->entityManager->createQueryBuilder()
            ->select('online_entry')
            ->from(OnlineEntry::class, 'online_entry')
            ->innerJoin('online_entry.entry', 'entry')
            ->where('entry.round = :roundId')
            ->setParameter('roundId', strtolower($roundId))
            ->getQuery()
            ->getResult();

        return $onlineEntries;
    }

    public function save(OnlineEntry $onlineEntry): void
    {
        $this->entityManager->persist($onlineEntry);
    }

    public function delete(OnlineEntry $onlineEntry): void
    {
        $this->entityManager->remove($onlineEntry);
    }
}
