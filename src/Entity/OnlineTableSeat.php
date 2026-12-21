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
use SpeedPuzzling\Web\Value\OnlineTableSeatStatus;

/**
 * Somebody at a table of the lounge (venue-parts.md §4 "Tables", "As built: F3"): a participant **sitting** or
 * **knocking** (a "Knock first" table: the people sitting there answer within 60 s, else it is a no), or a host
 * **visiting** (`host`, never one of the 8 seats - the table sees "A moderator is here").
 *
 * A seat counts only while its person may be in the lounge now and their page is there (LoungeTables - the read rule):
 * nobody still solving, none taken before a round of theirs began, none of a page gone for a minute. The row is deleted
 * on leaving, a no, the table's close and whatever takes a person out of the lounge. Written under LoungeLock only -
 * of its own lounge day, with two exceptions that only delete: a take-out (TakePersonOutOfVenue) deletes the person's
 * seats of every day of the event under the lock of the day it was asked for, and a live-video ban deletes, without a
 * lock, the seats of a lounge day that no longer exists (nobody reads that lounge any more).
 */
#[Entity]
#[UniqueConstraint(name: 'online_table_seat_participant', columns: ['table_id', 'participant_id'])]
#[UniqueConstraint(name: 'online_table_seat_host', columns: ['table_id', 'host_id'])]
class OnlineTableSeat
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public OnlineTable $table,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, length: 16, enumType: OnlineTableSeatStatus::class)]
        public OnlineTableSeatStatus $status,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $since,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionParticipant $participant = null,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|Player $host = null,
    ) {
    }

    /**
     * A knock answered with yes: they sit from now on (their page offers "Sit down" - a tap, for the sound on an iPhone)
     */
    public function letIn(DateTimeImmutable $at): void
    {
        $this->status = OnlineTableSeatStatus::Sitting;
        $this->since = $at;
    }

    /**
     * The same person at the same table again (a seat that no longer counted - gone, a knock run out): one row per person
     * and table, so it is taken anew
     */
    public function takeAgain(OnlineTableSeatStatus $status, DateTimeImmutable $at): void
    {
        $this->status = $status;
        $this->since = $at;
    }

    public function isSitting(): bool
    {
        return $this->status === OnlineTableSeatStatus::Sitting;
    }

    public function isKnocking(): bool
    {
        return $this->status === OnlineTableSeatStatus::Knocking;
    }

    public function isVisiting(): bool
    {
        return $this->status === OnlineTableSeatStatus::Visiting;
    }
}
