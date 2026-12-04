<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * A week of a league: one score per team per week, its best over the week's rounds of its division (LeagueWeekRound -
 * nights, venues, make-ups). `name` null = "Week N" by position; `starts_on` lets new rounds find their week by date
 * (the week whose starts_on ≤ the round's local day < starts_on + 7); `counts` false = a week that never counts (an
 * awards night kept as a week). At most League::MAX_WEEKS.
 */
#[Entity]
class LeagueWeek
{
    public const int NAME_MAX_LENGTH = 60;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public League $league,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT)]
        public int $position,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::NAME_MAX_LENGTH, nullable: true)]
        public null|string $name = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $startsOn = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => true])]
        public bool $counts = true,
    ) {
    }

    public function change(int $position, null|string $name, null|DateTimeImmutable $startsOn, bool $counts): void
    {
        $this->position = $position;
        $this->name = $name;
        $this->startsOn = $startsOn;
        $this->counts = $counts;
    }

    public function moveTo(int $position): void
    {
        $this->position = $position;
    }
}
