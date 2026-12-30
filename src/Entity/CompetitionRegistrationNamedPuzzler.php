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
 * Another puzzler somebody named when they registered (registration.md "Own questions"). It registers nobody and holds no place.
 */
#[Entity]
class CompetitionRegistrationNamedPuzzler
{
    /**
     * The account they were picked from. The name came from its profile, so the row goes with the account - by the database
     * too, whoever deletes it; a name that was only typed has no account and stays.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|Player $player = null;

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
        #[Immutable]
        #[Column]
        public string $name,
    ) {
    }

    public function link(null|Player $player): void
    {
        $this->player = $player;
    }
}
