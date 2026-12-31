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
use SpeedPuzzling\Web\Value\EventAsKnown;
use SpeedPuzzling\Web\Value\EventChange;

/**
 * What somebody going to an event was last told of it, or saw when they registered (docs/features/event-changed.md). The job
 * compares it with the event as it is now. One per person and event.
 */
#[Entity]
#[UniqueConstraint(columns: ['player_id', 'competition_id'])]
class EventAsTold
{
    /**
     * EventAsKnown::toArray(). Null = whatever is there now is what they know: they changed the event themselves, are not
     * going (any more), it is not public, or it is over
     *
     * @var null|array<string, mixed>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, nullable: true)]
    public null|array $known;

    /** The changes that wait to be told once nobody edits any more (EventComparison::$fingerprint), and since when */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 32, nullable: true)]
    public null|string $waitingChanges = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $waitingSince = null;

    /**
     * EventChange::toArray() - what the line in the bell is about
     *
     * @var list<array{kind: string, round: null|string, day: bool}>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, options: ['default' => '[]'])]
    public array $changes = [];

    /** Their one line about this event: it moves to the top when something changes again */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Notification $notification = null;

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
        public Competition $competition,
        EventAsKnown $known,
    ) {
        $this->known = $known->toArray();
    }

    /**
     * Nothing of it is news, or what was has been taken back
     */
    public function takeAsKnown(EventAsKnown $known): void
    {
        $this->known = $known->toArray();
        $this->waitingChanges = null;
        $this->waitingSince = null;
    }

    /**
     * @param EventAsKnown $meanwhile what they know without the changes
     */
    public function waitWith(string $changes, EventAsKnown $meanwhile, DateTimeImmutable $now): void
    {
        $this->known = $meanwhile->toArray();

        // Somebody is still editing: the wait begins again
        if ($this->waitingChanges !== $changes) {
            $this->waitingChanges = $changes;
            $this->waitingSince = $now;
        }
    }

    /**
     * @param list<EventChange> $changes
     */
    public function tell(array $changes, EventAsKnown $known, Notification $notification): void
    {
        // A line nobody opened yet goes on saying what it said
        $unread = $this->notification === $notification && $notification->readAt === null ? array_map(EventChange::fromArray(...), $this->changes) : [];

        foreach ($unread as $earlier) {
            $again = array_find_key($changes, static fn (EventChange $change): bool => $change->isAboutTheSameAs($earlier));

            if ($again === null) {
                $changes[] = $earlier;
            } elseif ($earlier->onAnotherDay) {
                $changes[$again] = $earlier;
            }
        }

        $this->changes = array_map(static fn (EventChange $change): array => $change->toArray(), $changes);
        $this->notification = $notification;
        $this->takeAsKnown($known);
    }

    /**
     * From the next look on they are taken to know what is there then
     */
    public function startAnew(): void
    {
        $this->known = null;
        $this->waitingChanges = null;
        $this->waitingSince = null;
    }
}
