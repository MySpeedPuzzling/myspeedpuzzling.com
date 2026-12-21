<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\ParameterType;
use SpeedPuzzling\Web\Value\DataImport\PuzzleTrackerPhoto;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\DataImport;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\DataImportNotFound;
use SpeedPuzzling\Web\Value\DataImportLimits;
use SpeedPuzzling\Web\Value\DataImportStatus;

readonly final class DataImportRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(DataImport $import): void
    {
        $this->entityManager->persist($import);
    }

    /**
     * The whole import - its sheets and rows go with it (foreign keys)
     */
    public function delete(DataImport $import): void
    {
        $this->entityManager->remove($import);
    }

    public function find(string $importId): null|DataImport
    {
        if (Uuid::isValid($importId) === false) {
            return null;
        }

        return $this->entityManager->find(DataImport::class, $importId);
    }

    /**
     * The player's own import - another player's is "not found" like one that does not exist.
     *
     * @throws DataImportNotFound
     */
    public function getOwnedBy(string $importId, string $playerId): DataImport
    {
        $import = $this->find($importId);

        if ($import === null || $import->isOwnedBy(strtolower($playerId)) === false) {
            throw new DataImportNotFound();
        }

        return $import;
    }

    /**
     * @param list<DataImportStatus> $statuses
     */
    public function countOf(Player $player, array $statuses): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(i.id)')
            ->from(DataImport::class, 'i')
            ->where('i.player = :player')
            ->andWhere('i.status IN (:statuses)')
            ->setParameter('player', $player)
            ->setParameter('statuses', $statuses)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The other imports of the player that were read - or are being read - from the very same bytes, the oldest
     * first. Not one that is
     * discarded, nor one whose reading failed (the new upload is then the player's next try).
     *
     * @return list<DataImport>
     */
    public function liveOfSameFile(DataImport $import, string $sha256): array
    {
        /** @var list<DataImport> $same */
        $same = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(DataImport::class, 'i')
            ->where('i.player = :player')
            ->andWhere('i.fileSha256 = :sha256')
            ->andWhere('i.id <> :id')
            ->andWhere('i.status IN (:statuses)')
            ->setParameter('player', $import->player)
            ->setParameter('sha256', $sha256)
            ->setParameter('id', $import->id)
            ->setParameter('statuses', [DataImportStatus::Reading, DataImportStatus::SettingUp, DataImportStatus::Reviewing, DataImportStatus::Done])
            ->orderBy('i.createdAt', 'ASC')
            ->setMaxResults(20)
            ->getQuery()
            ->getResult();

        return $same;
    }

    /**
     * Uploaded imports nobody started to read whose file is still there: never asked for (uploaded before reading
     * existed) and resting since `$restingSince`, or asked for before `$requestedBefore` (the message was lost).
     *
     * @return list<string> ids
     */
    public function idsWaitingToBeRead(DateTimeImmutable $restingSince, DateTimeImmutable $requestedBefore, int $limit): array
    {
        /** @var list<array{id: UuidInterface}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('i.id')
            ->from(DataImport::class, 'i')
            ->where('i.status = :status')
            ->andWhere('i.fileKey IS NOT NULL')
            ->andWhere('(i.readRequestedAt IS NULL AND i.lastActivityAt < :resting) OR i.readRequestedAt < :requested')
            ->setParameter('status', DataImportStatus::Uploaded)
            ->setParameter('resting', $restingSince)
            ->setParameter('requested', $requestedBefore)
            ->orderBy('i.lastActivityAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): string => $row['id']->toString(), $rows);
    }

    /**
     * Imports "being read" that wrote nothing since the moment given: their worker died.
     *
     * @return list<string> ids
     */
    public function idsReadingWithoutProgressSince(DateTimeImmutable $since, int $limit): array
    {
        /** @var list<array{id: UuidInterface}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('i.id')
            ->from(DataImport::class, 'i')
            ->where('i.status = :status')
            ->andWhere('i.lastActivityAt < :since')
            ->setParameter('status', DataImportStatus::Reading)
            ->setParameter('since', $since)
            ->orderBy('i.lastActivityAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): string => $row['id']->toString(), $rows);
    }

    /**
     * Read imports that wrote nothing since the moment given although a sheet of theirs still waits for a step that
     * runs by itself: it has no mapping yet, or its rows are not parsed for its mapping. Only
     * imports read after `$readAfter`: a step that fails every time is not tried for ever. A read in SQL: the sheet's
     * questions live in its mapping's JSON.
     *
     * @return list<string> ids
     */
    public function idsSetUpStandingSince(DateTimeImmutable $since, DateTimeImmutable $readAfter, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->entityManager->getConnection()->executeQuery(<<<SQL
SELECT data_import.id
FROM data_import
WHERE data_import.status = :status
    AND data_import.last_activity_at < :since
    AND data_import.read_finished_at > :readAfter
    AND EXISTS (
        SELECT 1
        FROM data_import_sheet sheet
        WHERE sheet.import_id = data_import.id
            AND sheet.set_up_failure IS NULL
            AND (
                sheet.mapping_version = 0
                OR (
                    sheet.parsed_version IS DISTINCT FROM sheet.mapping_version
                    AND (sheet.parsing_started_at IS NULL OR sheet.parsing_started_at < :since)
                )
            )
    )
ORDER BY COALESCE(data_import.pairing_alive_at, data_import.last_activity_at)
LIMIT :limit
SQL, [
            'status' => DataImportStatus::SettingUp->value,
            'since' => $since->format('Y-m-d H:i:s'),
            'readAfter' => $readAfter->format('Y-m-d H:i:s'),
            'limit' => $limit,
        ])->fetchFirstColumn();

        return $ids;
    }

    /**
     * Imports being set up whose pairing did not come to rest (docs/features/data-import/pairing.md "When a run
     * fails") although a sheet of theirs is parsed and nothing was written since the moment given: a run failed (a
     * puzzle merge beside it), its message was lost - or the import was parsed before the pairing existed. Asked for
     * a bounded number of times, and only for imports read after `$readAfter`.
     *
     * @return list<string> ids
     */
    public function idsPairingStandingSince(DateTimeImmutable $since, DateTimeImmutable $readAfter, int $limit): array
    {
        $aRunWouldLookAt = DataImportPuzzleRepository::sqlARunWouldLookAt('unlooked', 'data_import');
        /** @var list<string> $ids */
        $ids = $this->entityManager->getConnection()->executeQuery(<<<SQL
SELECT data_import.id
FROM data_import
WHERE data_import.status = :status
    -- ... or it did, but a puzzle is undecided, never looked at, and a run would look at it: "still looking"
    -- without a run. Bounded by what that run changes (DataImportPuzzleRepository::sqlARunWouldLookAt())
    AND (data_import.paired_at IS NULL OR EXISTS (
        SELECT 1
        FROM data_import_puzzle unlooked
        WHERE unlooked.import_id = data_import.id
            AND {$aRunWouldLookAt}
    ))
    AND data_import.cells_wiped_at IS NULL
    AND data_import.pairing_requeues < :maxRequeues
    -- The pairing's own sign of life - the player's decisions and answers move last_activity_at, not this
    AND COALESCE(data_import.pairing_alive_at, data_import.last_activity_at) < :since
    AND data_import.read_finished_at > :readAfter
    AND EXISTS (
        SELECT 1
        FROM data_import_sheet sheet
        WHERE sheet.import_id = data_import.id
            AND sheet.parsed_version IS NOT NULL
    )
ORDER BY data_import.last_activity_at
LIMIT :limit
SQL, [
            'status' => DataImportStatus::SettingUp->value,
            'since' => $since->format('Y-m-d H:i:s'),
            'readAfter' => $readAfter->format('Y-m-d H:i:s'),
            'maxRequeues' => DataImportLimits::MAX_SET_UP_ATTEMPTS,
            'limit' => $limit,
        ])->fetchFirstColumn();

        return $ids;
    }

    /**
     * Google sheets "being fetched" - waiting for the worker or with it - without any news since the moment given:
     * the message was lost or the worker died.
     *
     * @return list<string> ids
     */
    public function idsFetchingWithoutProgressSince(DateTimeImmutable $since, int $limit): array
    {
        /** @var list<array{id: UuidInterface}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('i.id')
            ->from(DataImport::class, 'i')
            ->where('i.status = :status')
            ->andWhere('i.lastActivityAt < :since')
            ->setParameter('status', DataImportStatus::Fetching)
            ->setParameter('since', $since)
            ->orderBy('i.lastActivityAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): string => $row['id']->toString(), $rows);
    }

    /**
     * Uploads the browser never confirmed.
     *
     * @return list<DataImport>
     */
    public function uploadsStartedBefore(DateTimeImmutable $before, int $limit): array
    {
        /** @var list<DataImport> $imports */
        $imports = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(DataImport::class, 'i')
            ->where('i.status = :status')
            ->andWhere('i.createdAt < :before')
            ->setParameter('status', DataImportStatus::Uploading)
            ->setParameter('before', $before)
            ->orderBy('i.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $imports;
    }

    /**
     * Imports whose file is still in object storage although it was created before the moment given - a confirmed
     * upload or anything after it, never a discarded one (those go whole).
     *
     * @return list<DataImport>
     */
    public function withFileCreatedBefore(DateTimeImmutable $before, int $limit): array
    {
        /** @var list<DataImport> $imports */
        $imports = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(DataImport::class, 'i')
            ->where('i.fileKey IS NOT NULL')
            ->andWhere('i.status NOT IN (:statuses)')
            ->andWhere('i.createdAt < :before')
            // … nor a Google sheet that was never fetched: it has no file, and its key must stay for "Try again"
            ->setParameter('statuses', [DataImportStatus::Uploading, DataImportStatus::Fetching, DataImportStatus::FetchFailed, DataImportStatus::Discarded])
            ->setParameter('before', $before)
            ->orderBy('i.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $imports;
    }

    /**
     * @return list<DataImport>
     */
    public function discardedBefore(DateTimeImmutable $before, int $limit): array
    {
        /** @var list<DataImport> $imports */
        $imports = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(DataImport::class, 'i')
            ->where('i.status = :status')
            ->andWhere('i.discardedAt < :before')
            ->setParameter('status', DataImportStatus::Discarded)
            ->setParameter('before', $before)
            ->orderBy('i.discardedAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $imports;
    }

    /**
     * Imports whose player asked for their photos, with photos of results that are there still to bring and nothing
     * tried since: a turn was lost - or a puzzle was matched later and its result has just come.
     *
     * @return list<string>
     */
    public function idsPhotosStandingSince(DateTimeImmutable $since, int $limit): array
    {
        $pattern = PuzzleTrackerPhoto::PATTERN;

        /** @var list<string> $ids */
        $ids = $this->entityManager->getConnection()->executeQuery(<<<SQL
SELECT data_import.id
FROM data_import
WHERE data_import.photos_asked_for_at IS NOT NULL
    AND data_import.photos_alive_at < :since
    AND data_import.discarded_at IS NULL
    AND data_import.cells_wiped_at IS NULL
    AND EXISTS (
        SELECT 1
        FROM data_import_row r
        JOIN puzzle_solving_time result ON result.id = COALESCE(r.solving_time_id, r.already_yours_solving_time_id) AND result.player_id = data_import.player_id
        WHERE r.import_id = data_import.id
            AND r.photo IS NULL
            AND r.parsed->>'pictureUrl' ~ '{$pattern}'
    )
ORDER BY data_import.photos_alive_at
LIMIT :limit
SQL, ['since' => $since->format('Y-m-d H:i:s'), 'limit' => $limit], ['limit' => ParameterType::INTEGER])->fetchFirstColumn();

        return $ids;
    }
}
