<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\MonthReadyToTell;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\QuietNotice;

/**
 * Everybody who said yes to "your month is ready", and who of them was not told of this one yet (docs/features/quiet-notices.md)
 */
readonly final class GetMonthReadyToTell
{
    /** Longer than the days it is told on, shorter than the time to the next month's */
    private const int TOLD_WITHIN_DAYS = 15;

    public function __construct(
        private Connection $database,
        private GetUntoldReaders $getUntoldReaders,
    ) {
    }

    /**
     * @return list<MonthReadyToTell>
     */
    public function all(): array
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
ORDER BY answer.player_id
SQL,
            ['notice' => QuietNotice::MonthReady->value],
        );

        return array_map(static fn (array $row): MonthReadyToTell => new MonthReadyToTell(
            playerId: $row['player_id'],
            timezone: $row['timezone'],
            country: CountryCode::fromCode($row['country']),
            saidYesAt: new DateTimeImmutable($row['answered_at'], $utc),
        ), $rows);
    }

    /**
     * @param list<string> $readerIds a portion of them (GetUntoldReaders)
     *
     * @return list<string>
     */
    public function untold(array $readerIds, DateTimeImmutable $now): array
    {
        return $this->getUntoldReaders->among($readerIds, QuietNotice::MonthReady, $now->modify('-' . self::TOLD_WITHIN_DAYS . ' days'));
    }
}
