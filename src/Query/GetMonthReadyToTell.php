<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\MonthReadyToTell;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\QuietNotice;

/**
 * Everybody who said yes to "your month is ready" and was not told of this one yet (docs/features/quiet-notices.md)
 */
readonly final class GetMonthReadyToTell
{
    /** Longer than the days it is told on, shorter than the time to the next month's */
    private const int TOLD_WITHIN_DAYS = 15;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<MonthReadyToTell>
     */
    public function all(DateTimeImmutable $now): array
    {
        $utc = new DateTimeZone('UTC');

        /** @var list<array{player_id: string, timezone: null|string, country: null|string, answered_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT answer.player_id, player.timezone, player.country, answer.answered_at
FROM quiet_notice_answer answer
INNER JOIN player ON player.id = answer.player_id
WHERE answer.notice = :notice
    AND answer.is_on = true
    AND NOT EXISTS (
        SELECT 1 FROM notification told
        WHERE told.player_id = answer.player_id AND told.type = :told AND told.notified_at > :toldAfter
    )
ORDER BY answer.player_id
SQL,
            [
                'notice' => QuietNotice::MonthReady->value,
                'told' => NotificationType::MonthReady->value,
                'toldAfter' => $now->setTimezone($utc)->modify('-' . self::TOLD_WITHIN_DAYS . ' days')->format('Y-m-d H:i:s'),
            ],
        );

        return array_map(static fn (array $row): MonthReadyToTell => new MonthReadyToTell(
            playerId: $row['player_id'],
            timezone: $row['timezone'],
            country: CountryCode::fromCode($row['country']),
            saidYesAt: new DateTimeImmutable($row['answered_at'], $utc),
        ), $rows);
    }
}
