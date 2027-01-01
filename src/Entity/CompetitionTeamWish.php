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

/**
 * Somebody in a pair or team wants another person on a free place of it (registration.md "Own questions"). It holds no place: it waits
 * for the organisers. Their yes puts the person in, which ends it; their no stays, so that whoever asked reads it.
 */
#[Entity]
class CompetitionTeamWish
{
    // The organisers' no, never undone. Null: it waits
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $declinedAt = null;

    // Whom the organisers put in for it. Taken out again, by the undo too, they are asked for as before
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|CompetitionParticipant $addedAs = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionTeam $team,
        // As the person who asked saw it
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public string $name,
        // Picked from the suggestions - null: only typed. The name came from the profile, so the row goes with the account
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|Player $player,
        // Out of the event they ask for nobody
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $askedBy,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $askedAt,
    ) {
    }

    /**
     * Whoever asked has left the pair or team, or the person is in it by now
     *
     * @param array<string, null|string> $members participant id => account of who is in the team
     */
    public function isOver(array $members): bool
    {
        return array_key_exists($this->askedBy->id->toString(), $members) === false
            || ($this->player !== null && in_array($this->player->id->toString(), $members, true))
            || ($this->addedAs !== null && array_key_exists($this->addedAs->id->toString(), $members));
    }

    /** Asked for again by the same one, this time picked from the suggestions */
    public function isThem(Player $player): void
    {
        $this->player = $player;
    }

    /** "This is not me" to whoever asked: the name stays, without the account */
    public function isNotThem(): void
    {
        $this->player = null;
    }

    /** The person's name was deleted for good (hidden-names.md "Deleting a name") */
    public function deleteName(string $deletedName): void
    {
        $this->name = $deletedName;
    }

    public function added(CompetitionParticipant $as): void
    {
        $this->addedAs = $as;
    }

    public function decline(DateTimeImmutable $now): void
    {
        $this->declinedAt ??= $now;
    }
}
