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
use LogicException;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\EventCollectionAdders;
use SpeedPuzzling\Web\Value\EventCollectionViewers;

/**
 * The puzzles people bring to an event (docs/features/collections/event-collections.md): one collection for an event or a
 * date (`competition`) or for a whole series (`series`) - exactly one of the two. Not a player's `collection`: it belongs
 * to the event, is free and goes with the event, and its entries never count as anybody's owned puzzles.
 *
 * The row exists once an organiser turned it on; turned off it keeps its entries and people. Who may see it and add to it
 * is decided by EventCollectionAccess only.
 */
#[Entity]
#[UniqueConstraint(columns: ['competition_id'])]
#[UniqueConstraint(columns: ['series_id'])]
class EventCollection
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN)]
    public bool $enabled = true;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $changedAt;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|Competition $competition,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionSeries $series,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, length: 20, enumType: EventCollectionAdders::class)]
        public EventCollectionAdders $whoCanAdd,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, length: 20, enumType: EventCollectionViewers::class)]
        public EventCollectionViewers $whoCanSee,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
        if (($competition === null) === ($series === null)) {
            throw new LogicException('An event collection belongs to one event or to one series.');
        }

        $this->changedAt = $createdAt;
    }

    /**
     * Turns it on (again) or changes its answers - both are always given together
     */
    public function turnOn(EventCollectionAdders $whoCanAdd, EventCollectionViewers $whoCanSee, DateTimeImmutable $now): void
    {
        $this->enabled = true;
        $this->whoCanAdd = $whoCanAdd;
        $this->whoCanSee = $whoCanSee;
        $this->changedAt = $now;
    }

    /**
     * Its event became a series itself (ConvertCompetitionToSeries without keeping it as an edition): the collection is the
     * whole series' from now on, with its puzzles, people and answers
     */
    public function moveToSeries(CompetitionSeries $series): void
    {
        $this->competition = null;
        $this->series = $series;
    }

    /**
     * Hidden from everybody; the entries and the chosen people stay and come back when it is turned on again
     */
    public function turnOff(DateTimeImmutable $now): void
    {
        $this->enabled = false;
        $this->changedAt = $now;
    }
}
