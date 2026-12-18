<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * What the moderation page lists of a lounge (docs/features/online-competitions/venue-parts.md §4 "Moderation") -
 * for its hosts, by the organiser's names (OnlinePeople::forOrganiser(), resolved by the page): open reports, the chat
 * (newest first, deleted lines marked) and the log "What happened" (newest first). Three statements.
 *
 * @phpstan-type ModerationReport array{id: string, messageId: string, from: null|string, text: string, count: int, reportedAt: DateTimeImmutable}
 * @phpstan-type ModerationChatLine array{id: string, from: null|string, host: bool, text: string, at: DateTimeImmutable, deleted: bool}
 * @phpstan-type ModerationLogLine array{action: string, hostName: null|string, participantId: null|string, at: DateTimeImmutable}
 */
readonly final class GetLoungeModeration
{
    public const int CHAT = 60;
    public const int LOG = 30;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<ModerationReport>
     */
    public function openReports(string $scope): array
    {
        /** @var list<array{id: string, message_id: string, participant_id: null|string, text: string, count: int|string, reported_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT DISTINCT ON (report.message_id)
    report.id, report.message_id, message.participant_id, report.text, report.reported_at,
    COUNT(*) OVER (PARTITION BY report.message_id) AS count
FROM online_message_report report
INNER JOIN online_message message ON message.id = report.message_id
WHERE message.scope = :scope AND report.answer IS NULL
ORDER BY report.message_id, report.reported_at
SQL,
            ['scope' => strtolower($scope)],
        );

        $reports = array_map(static fn (array $row): array => [
            'id' => strtolower($row['id']),
            'messageId' => strtolower($row['message_id']),
            'from' => $row['participant_id'] === null ? null : strtolower($row['participant_id']),
            'text' => $row['text'],
            'count' => (int) $row['count'],
            'reportedAt' => new DateTimeImmutable($row['reported_at']),
        ], $rows);
        usort($reports, static fn (array $a, array $b): int => $a['reportedAt'] <=> $b['reportedAt']);

        return $reports;
    }

    /**
     * @return list<ModerationChatLine>
     */
    public function chat(string $scope): array
    {
        /** @var list<array{id: string, participant_id: null|string, text: null|string, received_at: string, deleted_at: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT message.id, message.participant_id, message.text, message.received_at, message.deleted_at
FROM online_message message
WHERE message.scope = :scope AND message.channel = 'lounge'
ORDER BY message.scope_seq DESC
LIMIT :limit
SQL,
            ['scope' => strtolower($scope), 'limit' => self::CHAT],
        );

        return array_map(static fn (array $row): array => [
            'id' => strtolower($row['id']),
            'from' => $row['participant_id'] === null ? null : strtolower($row['participant_id']),
            'host' => $row['participant_id'] === null,
            'text' => (string) $row['text'],
            'at' => new DateTimeImmutable($row['received_at']),
            'deleted' => $row['deleted_at'] !== null,
        ], $rows);
    }

    /**
     * @return list<ModerationLogLine>
     */
    public function log(string $scope): array
    {
        /** @var list<array{action: string, host_name: null|string, host_code: null|string, participant_id: null|string, happened_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT logged.action, host.name AS host_name, host.code AS host_code, logged.participant_id, logged.happened_at
FROM online_moderation_action logged
LEFT JOIN player host ON host.id = logged.host_id
WHERE logged.scope = :scope
ORDER BY logged.happened_at DESC
LIMIT :limit
SQL,
            ['scope' => strtolower($scope), 'limit' => self::LOG],
        );

        return array_map(static fn (array $row): array => [
            'action' => $row['action'],
            'hostName' => $row['host_code'] === null ? null : PlayerDisplayName::of($row['host_name'], $row['host_code']),
            'participantId' => $row['participant_id'] === null ? null : strtolower($row['participant_id']),
            'at' => new DateTimeImmutable($row['happened_at']),
        ], $rows);
    }
}
