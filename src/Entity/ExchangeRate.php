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

/**
 * One Czech National Bank fixing: how many CZK one unit of the currency was on that day (docs/features/revenue.md).
 * The store payments and the MRR of non-CZK subscriptions are converted with it - Stripe payments carry Stripe's own.
 */
#[Entity]
#[Table(name: 'exchange_rate')]
#[UniqueConstraint(columns: ['day', 'currency'])]
class ExchangeRate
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
        #[Column(length: 3)]
        public string $currency,
        #[Immutable]
        #[Column(type: Types::DECIMAL, precision: 14, scale: 6)]
        public string $czkPerUnit,
    ) {
    }
}
