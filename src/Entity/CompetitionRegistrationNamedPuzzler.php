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
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;

/**
 * Another puzzler somebody named when they registered (registration.md "Own questions"). It registers nobody and holds no place.
 */
#[Entity]
class CompetitionRegistrationNamedPuzzler implements EntityWithEvents
{
    use HasEvents;

    /**
     * The account they were picked from. The name came from its profile, so the row goes with the account - by the database
     * too, whoever deletes it; a name that was only typed has no account and stays.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|Player $player;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne(inversedBy: 'namedPuzzlers')]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRegistrationAnswer $answer,
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $position,
        // As the person who named them saw it
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public string $name,
        null|Player $player = null,
    ) {
        $this->player = $player;

        if ($player !== null) {
            $this->recordThat(new RegistrationPlacesChanged($answer->participant->competition->id->toString()));
        }
    }

    /** The row goes: said by itself, the answer's own row may stay as it is */
    public function isNamedNoMore(): void
    {
        if ($this->player !== null) {
            $this->recordThat(new RegistrationPlacesChanged($this->answer->participant->competition->id->toString()));
        }
    }

    /** The person's name was deleted for good (hidden-names.md "Deleting a name") */
    public function deleteName(string $deletedName): void
    {
        $this->name = $deletedName;
    }

    /** "This is not me" (DeclineBeingNamedHandler): the words stay as they were written */
    public function isNotThem(): void
    {
        $this->player = null;
        $this->recordThat(new RegistrationPlacesChanged($this->answer->participant->competition->id->toString()));
    }
}
