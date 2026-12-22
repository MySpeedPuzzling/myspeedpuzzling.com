<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Repository\DataImportRowRepository;
use SpeedPuzzling\Web\Results\ImportPhotos;

readonly final class GetImportPhotos
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The player's own import only - of another one there is nothing.
     */
    public function ofImport(string $importId, string $playerId): ImportPhotos
    {
        $rows = DataImportRowRepository::sqlRowsLinkingToPhoto();

        /** @var false|array{under_way: bool, to_bring: int|string, added: int|string, failed: int|string, gone: int|string, for_match: int|string} $row */
        $row = $this->database->executeQuery(<<<SQL
SELECT
    bool_or(data_import.photos_asked_for_at IS NOT NULL AND data_import.photos_settled_at IS NULL) AS under_way,
    COUNT(*) FILTER (WHERE (result.id IS NOT NULL OR item.id IS NOT NULL) AND (r.photo = 'trying' OR (r.photo IS NULL AND photo_there.now = FALSE))) AS to_bring,
    COUNT(*) FILTER (WHERE (result.id IS NOT NULL OR item.id IS NOT NULL) AND r.photo = 'added') AS added,
    COUNT(*) FILTER (WHERE (result.id IS NOT NULL OR item.id IS NOT NULL) AND r.photo = 'failed') AS failed,
    COUNT(*) FILTER (WHERE (result.id IS NOT NULL OR item.id IS NOT NULL) AND r.photo = 'gone') AS gone,
    COUNT(*) FILTER (WHERE photo_waits.for_match) AS for_match
{$rows}
    AND data_import.player_id = :playerId
HAVING COUNT(*) > 0
SQL, ['importId' => $importId, 'playerId' => $playerId])->fetchAssociative();

        if ($row === false) {
            return new ImportPhotos(false, 0, 0, 0, 0, 0);
        }

        return new ImportPhotos($row['under_way'], (int) $row['to_bring'], (int) $row['added'], (int) $row['failed'], (int) $row['gone'], (int) $row['for_match']);
    }
}
