<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Exceptions\OnlineEntryNotFound;
use SpeedPuzzling\Web\Query\HasOnlineEntry;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineEventType;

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
     * Locks an online entry already loaded and reads it again (SELECT … FOR UPDATE) until the transaction ends: two
     * phones' `device.ready` at the same moment are taken one after the other (RecordOnlineEntryEventsHandler,
     * OnlineAutoReadyRule). Call it before changing anything on the entity - the refresh drops unsaved changes. An entry
     * created in this transaction is not in the database yet: nobody else can hold it, nothing to lock.
     */
    public function lockForUpdate(OnlineEntry $onlineEntry): void
    {
        if ($this->entityManager->getUnitOfWork()->isScheduledForInsert($onlineEntry)) {
            return;
        }

        $this->entityManager->refresh($onlineEntry, LockMode::PESSIMISTIC_WRITE);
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
     * Whether the round entry's phone has played (HasOnlineEntry, the rule the venue's people are compared by too)
     */
    public function hasOnlineEntry(string $entryId): bool
    {
        if (!Uuid::isValid($entryId)) {
            return false;
        }

        return (bool) $this->entityManager->getConnection()->fetchOne(
            'SELECT ' . HasOnlineEntry::condition('CAST(:entryId AS uuid)'),
            ['entryId' => $entryId],
        );
    }

    /**
     * Whether anything of a solve hangs on the round entry - a start its phone saw, a tap, pieces, a picture, a solve recorded
     * in advance. A phone that only waits in the lobby recorded nothing.
     */
    public function hasRecorded(string $entryId): bool
    {
        if (!Uuid::isValid($entryId)) {
            return false;
        }

        return (bool) $this->entityManager->getConnection()->fetchOne(
            'SELECT EXISTS (
                SELECT 1
                FROM online_entry
                WHERE online_entry.entry_id = :entryId
                    AND (
                        EXISTS (SELECT 1 FROM online_entry_event event WHERE event.online_entry_id = online_entry.id AND event.type IN (:types))
                        OR EXISTS (SELECT 1 FROM online_entry_media media WHERE media.online_entry_id = online_entry.id)
                        OR EXISTS (SELECT 1 FROM online_advance_run run WHERE run.online_entry_id = online_entry.id AND run.status <> :dropped)
                    )
            )',
            [
                'entryId' => strtolower($entryId),
                'types' => array_map(static fn (OnlineEventType $type): string => $type->value, [
                    OnlineEventType::StartSeen,
                    OnlineEventType::FinishCandidate,
                    OnlineEventType::FinishButton,
                    OnlineEventType::TimeUpPieces,
                    OnlineEventType::MediaUploaded,
                ]),
                'dropped' => OnlineAdvanceRunStatus::Dropped->value,
            ],
            ['types' => ArrayParameterType::STRING],
        );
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
