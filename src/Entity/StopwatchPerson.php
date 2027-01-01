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
use Doctrine\ORM\Mapping\OneToOne;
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
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $joinedAt = null;

    /**
     * Left, said "Not with me" or was taken out: no list shows the row any more. It stays because it remembers who must not
     * come back by the code
     */
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $goneAt = null;

    #[Column(options: ['default' => false])]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public bool $removedByOwner = false;

    /**
     * The clock of this person when everybody stops their own (StopwatchKind::Each). Their own stopwatch: deleted or reset by
     * them, the row stays
     */
    #[OneToOne]
    #[JoinColumn(onDelete: 'SET NULL')]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|Stopwatch $ownStopwatch = null;

    /**
     * How long after the common start the owner's phone stopped somebody who has no clock of their own. Not a moment: our dates
     * keep whole seconds, and the time would come out a second shorter than the phone showed
     */
    #[Column(nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|int $doneAfterMilliseconds = null;

    /**
     * Their one message about this stopwatch went out, for ever. Empty says only that none did, never why, and nothing the owner
     * sees reads it (docs/features/stopwatch.md "The invitation")
     */
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $invitedAt = null;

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
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public int $position,
    ) {
    }

    /**
     * "Back to 0:00" goes on with a new stopwatch, and with the same people. Whatever was measured belongs to the old one
     */
    public function goesOnWith(Stopwatch $stopwatch): void
    {
        $this->stopwatch = $stopwatch;
        $this->ownStopwatch = null;
        $this->doneAfterMilliseconds = null;
    }

    /**
     * From here on their own phone stops them
     */
    public function hasClock(Stopwatch $own): void
    {
        $this->ownStopwatch = $own;
        $this->doneAfterMilliseconds = null;
    }

    /**
     * They set their own clock back to 0:00 or deleted it: there is no time of theirs in it any more. The code lets them in again
     */
    public function givesUpTheirClock(DateTimeImmutable $at): void
    {
        $this->ownStopwatch = null;
        $this->leaves($at);
    }

    /**
     * The owner's phone stops somebody without a clock of their own, null = they still puzzle after all
     */
    public function isDoneAfter(null|int $milliseconds): void
    {
        $this->doneAfterMilliseconds = $milliseconds;
    }

    /**
     * The owner made it a stopwatch of one phone again: a name on the list, as if they had never joined
     */
    public function isOnlyAName(): void
    {
        $this->joinedAt = null;
    }

    /**
     * Somebody with an account who has no clock in it yet and was never told
     */
    public function canBeInvited(): bool
    {
        return $this->player !== null && $this->joinedAt === null && $this->goneAt === null && $this->invitedAt === null;
    }

    public function isInvited(DateTimeImmutable $now): void
    {
        $this->invitedAt = $now;
    }

    public function isGone(): bool
    {
        return $this->goneAt !== null;
    }

    public function isJoined(): bool
    {
        return $this->joinedAt !== null && $this->goneAt === null;
    }

    public function joins(DateTimeImmutable $at): void
    {
        $this->goneAt = null;
        $this->joinedAt ??= $at;
    }

    /**
     * By themselves, before joining ("Not with me") or after. The code lets them in again
     */
    public function leaves(DateTimeImmutable $at): void
    {
        $this->goneAt ??= $at;
        $this->joinedAt = null;
    }

    /**
     * The owner took them out: off every list, and no code of this stopwatch lets them in again. Also when they had left
     * already and the owner's page did not know it yet. Only for the × beside a name: another kind of stopwatch, or a list that is
     * cleared, bars nobody
     */
    public function takenOut(DateTimeImmutable $at): void
    {
        $this->goneAt ??= $at;
        $this->removedByOwner = true;
        $this->joinedAt = null;
    }

    /**
     * The owner added somebody who was gone: at the end of the list, and as if they had never been on it
     */
    public function comesBack(int $position): void
    {
        $this->goneAt = null;
        $this->removedByOwner = false;
        $this->joinedAt = null;
        $this->position = $position;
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
