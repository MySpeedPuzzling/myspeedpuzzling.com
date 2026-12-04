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
 * A ticket of a league team (an order number of a ticketing export, or the organiser's own): 0..n per team - tickets at
 * two venues, a merged team, a split order. Stored as LeagueEntrant::externalIdKey() (trimmed, lower case) and unique
 * per league, so one ticket never names two teams. A participant whose external id has the same key plays for the team
 * (docs/features/leagues/README.md "Who is which team"). Never shown publicly.
 */
#[Entity]
#[UniqueConstraint(name: 'league_entrant_ticket_unique', columns: ['league_id', 'external_id'])]
class LeagueEntrantTicket
{
    public const int EXTERNAL_ID_MAX_LENGTH = 100;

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
        public LeagueEntrant $entrant,
        #[Immutable]
        #[Column(length: self::EXTERNAL_ID_MAX_LENGTH)]
        public string $externalId,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * MergeLeagueEntrants: the ticket moves with the team merged into another one.
     */
    public function mergedInto(LeagueEntrant $entrant): void
    {
        $this->entrant = $entrant;
    }
}
