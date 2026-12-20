<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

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
 * A division of a league ("Competitive", "Relaxed") - its teams are ranked in their own table, and every week maps its own rounds to it. At most League::MAX_DIVISIONS; names unique per league, case ignored (SetLeagueDivisions).
 */
#[Entity]
class LeagueDivision
{
    public const int NAME_MAX_LENGTH = 60;
    public const int SHORT_NAME_MAX_LENGTH = 12;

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
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT)]
        public int $position,
        // The mark in tight spaces ("L1" - moving-divisions.md Part 1), prefilled from a mapped event division's short
        // label; null = none
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::SHORT_NAME_MAX_LENGTH, nullable: true)]
        public null|string $shortName = null,
    ) {
        $this->shortName = self::cleanShortName($shortName);
    }

    public function change(string $name, int $position): void
    {
        $this->name = $name;
        $this->position = $position;
    }

    public function changeShortName(null|string $shortName): void
    {
        $this->shortName = self::cleanShortName($shortName);
    }

    /**
     * Single spaces, empty = none, cut to the length.
     */
    public static function cleanShortName(null|string $shortName): null|string
    {
        $shortName = trim((string) preg_replace('/\s+/u', ' ', (string) $shortName));

        return $shortName === '' ? null : mb_substr($shortName, 0, self::SHORT_NAME_MAX_LENGTH);
    }
}
