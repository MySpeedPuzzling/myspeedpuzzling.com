<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\AppMetric;
use SpeedPuzzling\Web\Value\ClientDevice;

readonly final class AppMetricDayRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Two requests at once must both count: one atomic upsert, not a loaded entity.
     */
    public function increment(DateTimeImmutable $now, AppMetric $metric, ClientDevice $device, string $segment): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO app_metric_day (id, day, metric, device, segment, value)
             VALUES (:id, :day, :metric, :device, :segment, 1)
             ON CONFLICT (day, metric, device, segment) DO UPDATE SET value = app_metric_day.value + 1',
            [
                'id' => Uuid::uuid7()->toString(),
                'day' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'),
                'metric' => $metric->value,
                'device' => $device->value,
                'segment' => $segment,
            ],
        );
    }
}
