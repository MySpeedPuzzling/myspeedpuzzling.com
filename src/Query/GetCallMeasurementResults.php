<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CallMeasurementResultOverview;
use SpeedPuzzling\Web\Value\CallMeasurementWarmth;

readonly final class GetCallMeasurementResults
{
    public const int AT_MOST = 100;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<CallMeasurementResultOverview> the newest run first
     */
    public function newestFirst(): array
    {
        $query = <<<SQL
SELECT run_id, phone_name, mode, codec, detection, started_at, duration_seconds, battery_before, battery_after, warmth, text
FROM call_measurement_result
ORDER BY started_at DESC, id DESC
LIMIT :atMost
SQL;

        $results = [];

        foreach ($this->database->executeQuery($query, ['atMost' => self::AT_MOST])->fetchAllAssociative() as $row) {
            /** @var array{
             *     run_id: string,
             *     phone_name: null|string,
             *     mode: string,
             *     codec: string,
             *     detection: bool,
             *     started_at: string,
             *     duration_seconds: int,
             *     battery_before: null|int,
             *     battery_after: null|int,
             *     warmth: null|string,
             *     text: string,
             * } $row
             */
            $results[] = new CallMeasurementResultOverview(
                runId: $row['run_id'],
                phoneName: $row['phone_name'],
                mode: $row['mode'],
                codec: $row['codec'],
                detection: $row['detection'],
                startedAt: new DateTimeImmutable($row['started_at']),
                durationSeconds: $row['duration_seconds'],
                batteryBefore: $row['battery_before'],
                batteryAfter: $row['battery_after'],
                warmth: $row['warmth'] === null ? null : CallMeasurementWarmth::from($row['warmth']),
                text: $row['text'],
            );
        }

        return $results;
    }
}
