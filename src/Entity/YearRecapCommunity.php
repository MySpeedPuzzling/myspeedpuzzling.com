<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * The community's year for "Puzzled 2026" (docs/features/puzzled-2026.md): totals, the puzzle of the year podium and
 * the distributions the personalities and the "more puzzles than N %" line are read against. One row per year,
 * computed by ComputeYearRecapCommunityHandler at most once per 24 hours (RecapFreshness) - ids and numbers only.
 */
#[Entity]
class YearRecapCommunity
{
    /** @var array<string, mixed> */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, options: ['jsonb' => true])]
    public array $payload;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column]
    public int $factsVersion;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $computedAt;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(type: Types::SMALLINT, unique: true)]
        public int $year,
        array $payload,
        int $factsVersion,
        DateTimeImmutable $computedAt,
    ) {
        $this->payload = $payload;
        $this->factsVersion = $factsVersion;
        $this->computedAt = $computedAt;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function recompute(array $payload, int $factsVersion, DateTimeImmutable $now): void
    {
        $this->payload = $payload;
        $this->factsVersion = $factsVersion;
        $this->computedAt = $now;
    }
}
