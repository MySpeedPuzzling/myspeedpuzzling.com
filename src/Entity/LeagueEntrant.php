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
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;

/**
 * A team of a league (the ticket): the organiser's name for it, its division (required once the league has divisions -
 * checked by the handlers) and side, and its ticket (`external_id`, unique per league; the handlers also refuse a
 * duplicate that differs only in case or outer spaces, the way the read side matches it). Who played for it comes from
 * the events' participants: links (LeagueEntrantLink) or the same ticket / the same MSP player, derived on every read
 * (docs/features/leagues/README.md "Who is which team"). At most League::MAX_ENTRANTS.
 */
#[Entity]
#[UniqueConstraint(name: 'league_entrant_external_id_unique', columns: ['league_id', 'external_id'])]
class LeagueEntrant
{
    public const int NAME_MAX_LENGTH = 255;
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
        #[Column(length: self::NAME_MAX_LENGTH)]
        public string $name,
        #[Immutable]
        #[Column(length: 16, enumType: LeagueEntrantSource::class)]
        public LeagueEntrantSource $source,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|LeagueDivision $division = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|LeagueGroup $group = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::EXTERNAL_ID_MAX_LENGTH, nullable: true)]
        public null|string $externalId = null,
    ) {
    }

    /**
     * The ticket as stored and compared: outer spaces trimmed, empty = none.
     */
    public static function cleanExternalId(null|string $externalId): null|string
    {
        $externalId = trim((string) $externalId);

        return $externalId === '' ? null : $externalId;
    }

    /**
     * The key two tickets are the same by (case ignored) - the read side's trim/lower match.
     */
    public static function externalIdKey(string $externalId): string
    {
        return mb_strtolower(trim($externalId));
    }

    public function change(string $name, null|LeagueDivision $division, null|LeagueGroup $group, null|string $externalId): void
    {
        $this->name = $name;
        $this->division = $division;
        $this->group = $group;
        $this->externalId = $externalId;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function placeIn(null|LeagueDivision $division, null|LeagueGroup $group): void
    {
        $this->division = $division;
        $this->group = $group;
    }
}
