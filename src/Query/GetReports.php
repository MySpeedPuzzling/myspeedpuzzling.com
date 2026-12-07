<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\ConversationReportNotFound;
use SpeedPuzzling\Web\Results\ReportDetail;
use SpeedPuzzling\Web\Results\ReportOverview;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\ReportStatus;

/**
 * Chat reports ("Report conversation") for the admin moderation pages. A report stays listed when either side of the
 * chat deleted the account (DeletePlayerHandler keeps the report and the conversation, nulls the player links and
 * stores the deleted side's name on the conversation): the reporter is then null, the reported player has no id and
 * at most the stored name.
 */
readonly final class GetReports
{
    /**
     * Which side of the chat the reporter was. With the reporter's account deleted their side of the conversation is
     * null too, so the reporter was the side without a player (both gone = unknown, treated as the recipient side)
     */
    private const string REPORTER_IS_INITIATOR = <<<SQL
CASE
    WHEN cr.reporter_id IS NOT NULL THEN c.initiator_id IS NOT DISTINCT FROM cr.reporter_id
    ELSE c.initiator_id IS NULL AND c.recipient_id IS NOT NULL
END
SQL;

    private const string COLUMNS_AND_JOINS = <<<SQL
SELECT
    cr.id AS report_id,
    reporter.name AS reporter_name,
    reporter.code AS reporter_code,
    cr.reporter_id,
    reported.id AS reported_player_id,
    reported.name AS reported_player_name,
    reported.code AS reported_player_code,
    CASE
        WHEN reported.id IS NOT NULL THEN NULL
        WHEN c.initiator_id IS NULL AND c.recipient_id IS NULL AND cr.reporter_id IS NULL THEN NULL
        WHEN side.reporter_is_initiator THEN c.recipient_name
        ELSE c.initiator_name
    END AS reported_stored_name,
    cr.conversation_id,
    cr.reason,
    cr.status,
    cr.reported_at,
    cr.resolved_at,
    resolved_by.name AS resolved_by_name,
    cr.admin_note,
    p.name AS puzzle_name
FROM conversation_report cr
JOIN conversation c ON cr.conversation_id = c.id
CROSS JOIN LATERAL (SELECT %s AS reporter_is_initiator) side
LEFT JOIN player reporter ON cr.reporter_id = reporter.id
LEFT JOIN player reported ON reported.id = CASE WHEN side.reporter_is_initiator THEN c.recipient_id ELSE c.initiator_id END
LEFT JOIN player resolved_by ON cr.resolved_by_id = resolved_by.id
LEFT JOIN puzzle p ON c.puzzle_id = p.id
SQL;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array<ReportOverview>
     */
    public function pending(): array
    {
        $query = self::select() . <<<SQL

WHERE cr.status = :status
ORDER BY cr.reported_at ASC
SQL;

        $data = $this->database
            ->executeQuery($query, ['status' => ReportStatus::Pending->value])
            ->fetchAllAssociative();

        return array_map(static fn(array $row): ReportOverview => self::mapToOverview($row), $data);
    }

    /**
     * @return array<ReportOverview>
     */
    public function all(int $limit = 50, int $offset = 0): array
    {
        $query = self::select() . <<<SQL

ORDER BY cr.reported_at DESC
LIMIT :limit OFFSET :offset
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'limit' => $limit,
                'offset' => $offset,
            ])
            ->fetchAllAssociative();

        return array_map(static fn(array $row): ReportOverview => self::mapToOverview($row), $data);
    }

    /**
     * @throws ConversationReportNotFound
     */
    public function byId(string $reportId): ReportDetail
    {
        $query = self::select() . <<<SQL

WHERE cr.id = :reportId
SQL;

        $row = $this->database
            ->executeQuery($query, ['reportId' => $reportId])
            ->fetchAssociative();

        if ($row === false) {
            throw new ConversationReportNotFound();
        }

        $row = self::typed($row);

        return new ReportDetail(
            reportId: $row['report_id'],
            reporterName: PlayerDisplayName::orNull($row['reporter_name'], $row['reporter_code']),
            reporterCode: $row['reporter_code'],
            reporterId: $row['reporter_id'],
            reportedPlayerName: self::reportedName($row['reported_player_name'], $row['reported_player_code'], $row['reported_stored_name']),
            reportedPlayerCode: $row['reported_player_code'],
            reportedPlayerId: $row['reported_player_id'],
            conversationId: $row['conversation_id'],
            reason: $row['reason'],
            status: ReportStatus::from($row['status']),
            reportedAt: new DateTimeImmutable($row['reported_at']),
            puzzleName: $row['puzzle_name'],
            resolvedAt: $row['resolved_at'] !== null ? new DateTimeImmutable($row['resolved_at']) : null,
            resolvedByName: $row['resolved_by_name'],
            adminNote: $row['admin_note'],
        );
    }

    /**
     * @return array{pending: int, all: int}
     */
    public function countByStatus(): array
    {
        $query = <<<SQL
SELECT
    COUNT(*) FILTER (WHERE status = :pending) AS pending,
    COUNT(*) AS all_count
FROM conversation_report
SQL;

        /** @var array{pending: int|string, all_count: int|string}|false $row */
        $row = $this->database
            ->executeQuery($query, ['pending' => ReportStatus::Pending->value])
            ->fetchAssociative();

        return [
            'pending' => (int) ($row !== false ? $row['pending'] : 0),
            'all' => (int) ($row !== false ? $row['all_count'] : 0),
        ];
    }

    private static function select(): string
    {
        return sprintf(self::COLUMNS_AND_JOINS, self::REPORTER_IS_INITIATOR);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function mapToOverview(array $row): ReportOverview
    {
        $row = self::typed($row);

        return new ReportOverview(
            reportId: $row['report_id'],
            reporterName: PlayerDisplayName::orNull($row['reporter_name'], $row['reporter_code']),
            reporterCode: $row['reporter_code'],
            reportedPlayerName: self::reportedName($row['reported_player_name'], $row['reported_player_code'], $row['reported_stored_name']),
            reportedPlayerCode: $row['reported_player_code'],
            reportedPlayerId: $row['reported_player_id'],
            conversationId: $row['conversation_id'],
            reason: $row['reason'],
            status: ReportStatus::from($row['status']),
            reportedAt: new DateTimeImmutable($row['reported_at']),
            puzzleName: $row['puzzle_name'],
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array{
     *     report_id: string,
     *     reporter_name: null|string,
     *     reporter_code: null|string,
     *     reporter_id: null|string,
     *     reported_player_id: null|string,
     *     reported_player_name: null|string,
     *     reported_player_code: null|string,
     *     reported_stored_name: null|string,
     *     conversation_id: string,
     *     reason: string,
     *     status: string,
     *     reported_at: string,
     *     resolved_at: null|string,
     *     resolved_by_name: null|string,
     *     admin_note: null|string,
     *     puzzle_name: null|string,
     * }
     */
    private static function typed(array $row): array
    {
        /** @var array{
         *     report_id: string,
         *     reporter_name: null|string,
         *     reporter_code: null|string,
         *     reporter_id: null|string,
         *     reported_player_id: null|string,
         *     reported_player_name: null|string,
         *     reported_player_code: null|string,
         *     reported_stored_name: null|string,
         *     conversation_id: string,
         *     reason: string,
         *     status: string,
         *     reported_at: string,
         *     resolved_at: null|string,
         *     resolved_by_name: null|string,
         *     admin_note: null|string,
         *     puzzle_name: null|string,
         * } $row
         */
        return $row;
    }

    /**
     * The reported player's display name, or for a deleted account the name stored on the conversation (null = unknown)
     */
    private static function reportedName(null|string $name, null|string $code, null|string $storedName): null|string
    {
        return PlayerDisplayName::orNull($name, $code) ?? $storedName;
    }
}
