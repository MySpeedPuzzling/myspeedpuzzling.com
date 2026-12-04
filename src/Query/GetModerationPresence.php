<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\EscalationSubject;

/**
 * Who else has a review item open right now (docs/features/moderation-presence.md) - the names on the item's page and
 * the badges in its queue. One statement either way.
 */
readonly final class GetModerationPresence
{
    // An open page beats every minute (moderation_presence_controller.js); a hidden tab's timer may be throttled to
    // about once a minute, so one missed beat must not make the reviewer vanish
    public const int ACTIVE_SECONDS = 180;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string> the other reviewers' names, by name
     */
    public function othersOn(EscalationSubject $subject, string $subjectId, string $viewerId): array
    {
        return $this->othersOnEach($subject, [$subjectId], $viewerId)[strtolower($subjectId)] ?? [];
    }

    /**
     * @param array<string> $subjectIds
     * @return array<string, list<string>> subject id (lower case) => the other reviewers' names, by name - only items
     *     somebody has open
     */
    public function othersOnEach(EscalationSubject $subject, array $subjectIds, string $viewerId): array
    {
        $subjectIds = array_values(array_filter($subjectIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($subjectIds === []) {
            return [];
        }

        $rows = $this->database->fetchAllAssociative(<<<'SQL'
SELECT mp.subject_id, COALESCE(NULLIF(p.name, ''), '#' || p.code) AS label
FROM moderation_presence mp
JOIN player p ON p.id = mp.player_id
WHERE mp.subject = :subject
    AND mp.subject_id IN (:subjectIds)
    AND mp.player_id <> :viewerId
    AND mp.last_seen_at > :activeSince
ORDER BY label
SQL, [
            'subject' => $subject->value,
            'subjectIds' => $subjectIds,
            'viewerId' => $viewerId,
            'activeSince' => $this->clock->now()->modify('-' . self::ACTIVE_SECONDS . ' seconds')->format('Y-m-d H:i:s'),
        ], [
            'subjectIds' => ArrayParameterType::STRING,
        ]);

        $others = [];

        foreach ($rows as $row) {
            /** @var array{subject_id: string, label: string} $row */
            $others[strtolower($row['subject_id'])][] = $row['label'];
        }

        return $others;
    }
}
