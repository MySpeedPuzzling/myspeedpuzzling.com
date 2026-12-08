<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\Export\ExportableEventPhoto;
use SpeedPuzzling\Web\Value\EventPhotoKind;

/**
 * The photos the player uploaded to events' Community tabs (docs/features/data-export.md "event_photos",
 * docs/features/galleries.md §4.7) - their own data, every one of them: also of a draft or a past event, also one the
 * event's team hid. Official photos are the event's and stay out. One statement. Community uploads come with E3 -
 * until then the section is empty.
 */
readonly final class GetExportableEventPhotos
{
    public function __construct(
        private Connection $database,
        private string $uploadedAssetsBaseUrl,
    ) {
    }

    /**
     * @return list<ExportableEventPhoto>
     */
    public function byPlayerId(string $playerId): array
    {
        /** @var list<array{event_photo_id: string, event_id: string, event_name: string, event_series_name: null|string, uploaded_at: string, hidden_by_event: bool, path: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    ep.id AS event_photo_id,
    c.id AS event_id,
    c.name AS event_name,
    cs.name AS event_series_name,
    ep.created_at AS uploaded_at,
    (ep.hidden_at IS NOT NULL) AS hidden_by_event,
    ep.path
FROM event_photo ep
INNER JOIN competition c ON c.id = ep.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE ep.community_uploader_id = :playerId
    AND ep.kind = :community
    AND ep.removed_by_uploader_at IS NULL
ORDER BY ep.created_at, ep.id
SQL, [
            'playerId' => $playerId,
            'community' => EventPhotoKind::Community->value,
        ]);

        return array_map(fn (array $row): ExportableEventPhoto => ExportableEventPhoto::fromDatabaseRow($row, $this->uploadedAssetsBaseUrl), $rows);
    }
}
