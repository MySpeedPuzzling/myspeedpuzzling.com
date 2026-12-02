<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\ContentReportOverview;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;

/**
 * The admins' list of "Report"s on profiles, results and listings (moderation dashboard,
 * docs/features/content-reports.md) - admin tooling, sees everyone
 */
readonly final class GetContentReports
{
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
    resolver.name AS resolved_by_name
FROM content_report cr
LEFT JOIN player reporter ON reporter.id = cr.reporter_id
LEFT JOIN player reported ON reported.id = cr.reported_player_id
LEFT JOIN player resolver ON resolver.id = cr.resolved_by_id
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
             * } $row
             */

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
            );
        }, $rows);
    }
}
