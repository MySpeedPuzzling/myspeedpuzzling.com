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
use SpeedPuzzling\Web\Value\RegistrationLookTimes;

/**
 * When an organiser last looked at the changed answers of an event (CompetitionRegistrationChange). Each organiser has their own: two of
 * them do not read for each other. Goes when the answers go.
 */
#[Entity]
#[UniqueConstraint(name: 'competition_registration_look_unique', columns: ['competition_id', 'player_id'])]
class CompetitionRegistrationLook
{
    // What changed from here on is shown in this visit: when they looked in the visit before it
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $shownSince;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $lookedAt,
    ) {
        // The first look is the start: nothing before it is a change for them
        $this->shownSince = $lookedAt;
    }

    public function again(DateTimeImmutable $now): void
    {
        $this->shownSince = new RegistrationLookTimes($this->shownSince, $this->lookedAt)->shownAt($now);
        $this->lookedAt = $now;
    }
}
