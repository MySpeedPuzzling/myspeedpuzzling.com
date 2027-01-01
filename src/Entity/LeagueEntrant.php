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
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;

/**
 * A team of a league: the organiser's name for it, its division (required once the league has divisions - checked by
 * the handlers) and side. Its tickets are LeagueEntrantTicket rows (0..n). Who played for it comes from the events'
 * entries: entry overrides (LeagueEntryLink), participant links (LeagueEntrantLink) or the same ticket / the same MSP
 * player, derived on every read (docs/features/leagues/README.md "Who is which team"). `removed_at` = removed by the
 * organiser while it has a ticket (a tombstone: a re-import never brings it back; links and tickets stay, restore()
 * undoes it); a team without a ticket is deleted. At most League::MAX_ENTRANTS, removed ones included.
 */
#[Entity]
class LeagueEntrant
{
    public const int NAME_MAX_LENGTH = 255;
    public const int MAX_TICKETS = 20;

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
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $removedAt = null,
    ) {
    }

    /**
     * The key a ticket is stored and matched by (LeagueEntrantTicket::$externalId): outer spaces trimmed, lower case -
     * the read side's trim/lower match of a participant's external id. Empty = no ticket.
     *
     * PHP's trim() also strips tabs and line breaks and mb_strtolower() folds beyond ASCII, unlike PostgreSQL's
     * trim()/lower(): the read side folds participants' external ids with this method in PHP, never in SQL.
     */
    public static function externalIdKey(string $externalId): string
    {
        return mb_strtolower(trim($externalId));
    }

    public function change(string $name, null|LeagueDivision $division, null|LeagueGroup $group): void
    {
        $this->name = $name;
        $this->division = $division;
        $this->group = $group;
    }

    /**
     * The person's name was deleted for good (hidden-names.md "Deleting a name")
     *
     * @param \Closure(string): string $withoutName the text with the name replaced
     */
    public function deleteName(\Closure $withoutName): void
    {
        $this->name = mb_substr($withoutName($this->name), 0, self::NAME_MAX_LENGTH);
    }

    public function isRemoved(): bool
    {
        return $this->removedAt !== null;
    }

    /**
     * Removed by the organiser while it holds a ticket: kept as a tombstone, so a re-import does not bring it back.
     */
    public function remove(DateTimeImmutable $now): void
    {
        $this->removedAt ??= $now;
    }

    public function restore(): void
    {
        $this->removedAt = null;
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
