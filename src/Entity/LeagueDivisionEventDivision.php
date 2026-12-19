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
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * Which league division an event division is (docs/features/leagues/moving-divisions.md Part 1): with divisions from
 * the event a result counts in the league division its entry's event division is mapped to - stored on the league side,
 * never matched by name on read (a renamed event division must not empty a table). Filled by name or short label
 * (LeagueEventDivisionMapping) when the setting is switched on, when divisions are saved and when nights of an event with
 * divisions are added; changed on the divisions page (SetLeagueEventDivisions). One league division per event division
 * and league; an event division's, a league division's or a league's delete cascades it. Nothing of the event is written.
 */
#[Entity]
#[UniqueConstraint(name: 'league_division_event_division_unique', columns: ['league_division_id', 'competition_division_id'])]
#[UniqueConstraint(name: 'league_event_division_unique', columns: ['league_id', 'competition_division_id'])]
class LeagueDivisionEventDivision
{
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
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public LeagueDivision $leagueDivision,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionDivision $competitionDivision,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
    }

    public function mapTo(LeagueDivision $leagueDivision): void
    {
        $this->leagueDivision = $leagueDivision;
    }
}
