<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\QuietNotice;

/**
 * Who of these people still wants a quiet notice and was not told of it lately (docs/features/quiet-notices.md)
 *
 * Asked for a portion of people: so it goes through the player's own notifications. For everybody at once the planner reads the whole
 * table, and that in a job of every five minutes.
 */
readonly final class GetUntoldReaders
{
    public const int PORTION = 200;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $readerIds
     *
     * @return list<string>
     */
    public function among(array $readerIds, QuietNotice $notice, DateTimeImmutable $notSince): array
    {
        if ($readerIds === []) {
            return [];
        }

        /** @var list<string> */
        return $this->database->fetchFirstColumn(
            <<<SQL
SELECT answer.player_id
FROM quiet_notice_answer answer
WHERE answer.player_id = ANY(CAST(:readers AS UUID[]))
    AND answer.notice = :notice
    AND answer.is_on = true
    AND NOT EXISTS (
        SELECT 1 FROM notification told
        WHERE told.player_id = answer.player_id AND told.type = :told AND told.notified_at > :notSince
    )
ORDER BY answer.player_id
SQL,
            [
                'readers' => '{' . implode(',', $readerIds) . '}',
                'notice' => $notice->value,
                'told' => $notice->line()->value,
                'notSince' => $notSince->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );
    }
}
