<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Stores the feed counters' daily totals (FeedDailyStat).
 *
 * A native upsert instead of persist() - a documented bulk exception, as ApiUsageRepository: one copy merges hundreds of
 * counters into existing rows and may race another copy on the unique key, which the unit of work cannot do. Every
 * value is a total so far (never a delta), merged with GREATEST: a copy run twice, two at once or after a Redis restart
 * never lowers or doubles a number.
 */
readonly final class FeedDailyStatRepository
{
    private const int ROWS_PER_STATEMENT = 500;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array<string, int> $totals "platform|chip|metric" => count
     * @return int rows written
     */
    public function storeTotals(DateTimeImmutable $day, array $totals): int
    {
        $stored = 0;

        foreach (array_chunk($totals, self::ROWS_PER_STATEMENT, true) as $chunk) {
            $values = [];
            $parameters = ['day' => $day->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d')];
            $i = 0;

            foreach ($chunk as $field => $count) {
                $parts = explode('|', $field);

                if (count($parts) !== 3) {
                    continue;
                }

                $values[] = "(:id{$i}, :platform{$i}, :chip{$i}, :metric{$i}, :count{$i})";
                $parameters += [
                    "id{$i}" => Uuid::uuid7()->toString(),
                    "platform{$i}" => substr($parts[0], 0, 10),
                    "chip{$i}" => substr($parts[1], 0, 16),
                    "metric{$i}" => substr($parts[2], 0, 40),
                    "count{$i}" => $count,
                ];
                $i++;
            }

            if ($values === []) {
                continue;
            }

            $valuesSql = implode(",\n", $values);
            $stored += (int) $this->entityManager->getConnection()->executeStatement(
                <<<SQL
INSERT INTO feed_daily_stats (id, day, platform, chip, metric, count)
SELECT v.id::uuid, CAST(:day AS date), v.platform, v.chip, v.metric, v.count::int
FROM (VALUES {$valuesSql}) AS v(id, platform, chip, metric, count)
ON CONFLICT (day, platform, chip, metric) DO UPDATE SET count = GREATEST(feed_daily_stats.count, EXCLUDED.count)
SQL,
                $parameters,
            );
        }

        return $stored;
    }
}
