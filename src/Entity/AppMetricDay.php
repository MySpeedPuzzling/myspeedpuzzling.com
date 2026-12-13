<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Table;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\AppMetric;
use SpeedPuzzling\Web\Value\ClientDevice;

/**
 * A plain daily count (UTC day) that can be derived from no other table - docs/features/activity-analytics.md "Daily
 * counts". No person, no device id, no user agent: it holds no personal data and is kept for good.
 *
 * Written by AppMetricDayRepository: increment() for our own counts, replace() for the stores' numbers.
 */
#[Entity]
#[Table(name: 'app_metric_day')]
#[UniqueConstraint(columns: ['day', 'metric', 'device', 'segment'])]
class AppMetricDay
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(type: Types::DATE_IMMUTABLE)]
        public DateTimeImmutable $day,
        #[Immutable]
        #[Column(length: 32, enumType: AppMetric::class)]
        public AppMetric $metric,
        #[Immutable]
        #[Column(length: 16, enumType: ClientDevice::class)]
        public ClientDevice $device,
        // What the metric is split by (AppMetric says what); '' = not split - never null, the unique constraint must bite
        #[Immutable]
        #[Column(length: 64)]
        public string $segment,
        #[Immutable]
        #[Column(type: Types::INTEGER)]
        public int $value,
    ) {
    }
}
