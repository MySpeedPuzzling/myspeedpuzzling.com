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
 * A member of a pair/team hid the photos of a result another player added from their own profile
 * (docs/features/result-photos.md "Hide from my profile"). Only their profile's photo row, its "See all" grid and their
 * photo link leave it out - and only for everybody outside the result: the member and the others in the result still
 * see it there, marked. The result, its photos and the tracker's "Show to others" switch stay as they are.
 */
#[Entity]
#[UniqueConstraint(columns: ['player_id', 'puzzle_solving_time_id'])]
class ProfileHiddenResultPhotos
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PuzzleSolvingTime $puzzleSolvingTime,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $hiddenAt,
    ) {
    }
}
