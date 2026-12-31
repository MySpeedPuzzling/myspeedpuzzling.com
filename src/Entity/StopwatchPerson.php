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
use SpeedPuzzling\Web\Value\TeamComposition;

/**
 * Who solves with the owner of a stopwatch: a player, or a guest by name. The owner has no row, Stopwatch::$player says it
 */
#[Entity]
#[UniqueConstraint(columns: ['stopwatch_id', 'player_id'])]
class StopwatchPerson
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public Stopwatch $stopwatch,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|Player $player,
        #[Column(nullable: true)]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public null|string $guestName,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'SET NULL')]
        #[Immutable]
        public null|Player $addedBy,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        #[Immutable]
        public DateTimeImmutable $addedAt,
        #[Column]
        #[Immutable]
        public int $position,
    ) {
    }

    /**
     * "Back to 0:00" goes on with a new stopwatch, and with the same people
     */
    public function goesOnWith(Stopwatch $stopwatch): void
    {
        $this->stopwatch = $stopwatch;
    }

    /**
     * The person's name was deleted for good (hidden-names.md "Deleting a name")
     */
    public function deleteName(string $deletedName): void
    {
        $this->guestName = $deletedName;
    }

    /**
     * The same as in a pair or team: the account, or the name of a guest however it was written
     */
    public function memberKey(): string
    {
        return $this->player !== null
            ? $this->player->id->toString()
            : TeamComposition::guestMemberKey($this->guestName ?? '');
    }
}
