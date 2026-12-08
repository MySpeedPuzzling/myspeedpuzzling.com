<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\ContentReportOverview;
use SpeedPuzzling\Web\Results\ReportedEventPhoto;
use SpeedPuzzling\Web\Results\ReportedGallery;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;
use SpeedPuzzling\Web\Value\ResultPhotoPaths;

/**
 * The admins' list of "Report"s on profiles, results and listings (moderation dashboard,
 * docs/features/content-reports.md) - admin tooling, sees everyone: a reported result's photos too, whether shown to
 * others or not; a reported gallery's state now (hidden, who sees it, its current link for the admins' "Open")
 */
readonly final class GetContentReports
{
    // A reported result's photos as they are now (cover first) - the dashboard's "Remove photo" acts on these
    private const string SELECT = <<<SQL
SELECT
    cr.id AS report_id,
    cr.subject_type,
    cr.subject_id,
    cr.reason,
    cr.details,
    cr.content_snapshot,
    cr.status,
    cr.reported_at,
    cr.resolved_at,
    cr.admin_note,
    reporter.name AS reporter_name,
    reporter.code AS reporter_code,
    reported.id AS reported_player_id,
    reported.name AS reported_player_name,
    reported.code AS reported_player_code,
    resolver.name AS resolved_by_name,
    cr.photo_path,
    reported_time.finished_puzzle_photo AS result_cover,
    CASE WHEN reported_time.finished_puzzle_photo IS NOT NULL THEN (SELECT json_agg(rp.path ORDER BY rp.position) FROM result_photo rp WHERE rp.puzzle_solving_time_id = reported_time.id) END AS result_extra_photos,
    reported_gallery.id IS NOT NULL AS gallery_exists,
    reported_gallery.hidden_by_moderators_at IS NOT NULL AS gallery_hidden,
    reported_gallery.visibility AS gallery_visibility,
    reported_gallery.share_token AS gallery_token,
    reported_photo.id AS event_photo_id,
    reported_photo.path AS event_photo_path,
    reported_photo.kind AS event_photo_kind,
    reported_photo.competition_id AS event_photo_competition_id,
    reported_photo.competition_name AS event_photo_competition_name,
    reported_photo.hidden_at IS NOT NULL AS event_photo_hidden,
    reported_photo.removed_by_uploader_at IS NOT NULL AS event_photo_removed
FROM content_report cr
LEFT JOIN player reporter ON reporter.id = cr.reporter_id
LEFT JOIN player reported ON reported.id = cr.reported_player_id
LEFT JOIN player resolver ON resolver.id = cr.resolved_by_id
LEFT JOIN LATERAL (
    SELECT pst.id, pst.finished_puzzle_photo FROM puzzle_solving_time pst
    WHERE cr.subject_type = 'result' AND pst.id = CAST(cr.subject_id AS UUID)
) reported_time ON true
LEFT JOIN LATERAL (
    SELECT g.id, g.hidden_by_moderators_at, g.visibility, g.share_token FROM gallery g
    WHERE cr.subject_type = 'gallery' AND g.id = CAST(cr.subject_id AS UUID)
) reported_gallery ON true
LEFT JOIN LATERAL (
    SELECT ep.id, ep.path, ep.kind, ep.competition_id, c.name AS competition_name, ep.hidden_at, ep.removed_by_uploader_at
    FROM event_photo ep
    JOIN competition c ON c.id = ep.competition_id
    WHERE cr.subject_type = 'event_photo' AND ep.id = CAST(cr.subject_id AS UUID)
) reported_photo ON true
SQL;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<ContentReportOverview>
     */
    public function pending(): array
    {
        $query = self::SELECT . "\nWHERE cr.status = :pending\nORDER BY cr.reported_at ASC";

        return $this->map($this->database->fetchAllAssociative($query, ['pending' => ReportStatus::Pending->value]));
    }

    /**
     * @return list<ContentReportOverview>
     */
    public function all(int $limit = 50): array
    {
        $query = self::SELECT . "\nORDER BY cr.reported_at DESC\nLIMIT :limit";

        return $this->map($this->database->fetchAllAssociative($query, ['limit' => $limit]));
    }

    public function countPending(): int
    {
        $count = $this->database->fetchOne(
            'SELECT COUNT(*) FROM content_report WHERE status = :pending',
            ['pending' => ReportStatus::Pending->value],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<ContentReportOverview>
     */
    private function map(array $rows): array
    {
        return array_map(static function (array $row): ContentReportOverview {
            /** @var array{
             *     report_id: string,
             *     subject_type: string,
             *     subject_id: string,
             *     reason: string,
             *     details: null|string,
             *     content_snapshot: string,
             *     status: string,
             *     reported_at: string,
             *     resolved_at: null|string,
             *     admin_note: null|string,
             *     reporter_name: null|string,
             *     reporter_code: null|string,
             *     reported_player_id: null|string,
             *     reported_player_name: null|string,
             *     reported_player_code: null|string,
             *     resolved_by_name: null|string,
             *     photo_path: null|string,
             *     result_cover: null|string,
             *     result_extra_photos: null|string,
             *     gallery_exists: bool,
             *     gallery_hidden: bool,
             *     gallery_visibility: null|string,
             *     gallery_token: null|string,
             *     event_photo_id: null|string,
             *     event_photo_path: null|string,
             *     event_photo_kind: null|string,
             *     event_photo_competition_id: null|string,
             *     event_photo_competition_name: null|string,
             *     event_photo_hidden: null|bool,
             *     event_photo_removed: null|bool,
             * } $row
             */

            $resultPhotos = $row['result_cover'] !== null
                ? [$row['result_cover'], ...ResultPhotoPaths::fromJson($row['result_extra_photos'])]
                : [];

            return new ContentReportOverview(
                reportId: $row['report_id'],
                subjectType: ReportedContentType::from($row['subject_type']),
                subjectId: $row['subject_id'],
                reason: ContentReportReason::from($row['reason']),
                details: $row['details'],
                contentSnapshot: $row['content_snapshot'],
                status: ReportStatus::from($row['status']),
                reportedAt: new DateTimeImmutable($row['reported_at']),
                reporterName: $row['reporter_name'] ?? $row['reporter_code'],
                reporterCode: $row['reporter_code'],
                reportedPlayerId: $row['reported_player_id'],
                reportedPlayerName: $row['reported_player_name'] ?? $row['reported_player_code'],
                reportedPlayerCode: $row['reported_player_code'],
                resolvedAt: $row['resolved_at'] !== null ? new DateTimeImmutable($row['resolved_at']) : null,
                resolvedByName: $row['resolved_by_name'],
                adminNote: $row['admin_note'],
                photoPath: $row['photo_path'],
                resultPhotos: $resultPhotos,
                gallery: $row['gallery_exists'] ? new ReportedGallery(
                    hidden: $row['gallery_hidden'],
                    visibility: GalleryVisibility::from((string) $row['gallery_visibility']),
                    shareToken: (string) $row['gallery_token'],
                ) : null,
                eventPhoto: $row['event_photo_id'] !== null ? new ReportedEventPhoto(
                    photoId: $row['event_photo_id'],
                    path: (string) $row['event_photo_path'],
                    kind: EventPhotoKind::from((string) $row['event_photo_kind']),
                    competitionId: (string) $row['event_photo_competition_id'],
                    competitionName: (string) $row['event_photo_competition_name'],
                    hiddenByTeam: $row['event_photo_hidden'] === true,
                    removedByUploader: $row['event_photo_removed'] === true,
                ) : null,
            );
        }, $rows);
    }
}
