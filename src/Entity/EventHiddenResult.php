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
 * The organiser team hid a shared finish from the event's Community photos (docs/features/galleries.md §2.2). Keyed by
 * the result, like gallery items. Hiding never touches the result or its "Show to others" switch: the photos stay on
 * the result, the player's profile and galleries.
 */
#[Entity]
#[UniqueConstraint(columns: ['competition_id', 'puzzle_solving_time_id'])]
class EventHiddenResult
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        // Changes only when a duplicate copy is merged into the kept result (movedToResult())
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PuzzleSolvingTime $puzzleSolvingTime,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $hiddenBy,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $hiddenAt,
    ) {
    }

    /**
     * The duplicate this hide pointed at was deleted in favour of the kept result (KeepDuplicateCopyHandler)
     */
    public function movedToResult(PuzzleSolvingTime $kept): void
    {
        $this->puzzleSolvingTime = $kept;
    }
}
