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
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;

/**
 * Somebody who is on the event's list because this registration of a pair or team wrote their name down (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team"). Only of these people the captain
 * sees and sends the personal link, changes the name or takes them off the team: the link of anybody else the organisers have
 * on their list opens rounds, answers and results that are none of the captain's business.
 */
#[Entity]
#[UniqueConstraint(name: 'competition_team_place_person_unique', columns: ['registration_id', 'participant_id'])]
class CompetitionTeamPlace implements EntityWithEvents
{
    use HasEvents;

    // The captain corrected the name after it was written down: the organisers see it among what changed
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $renamedAt = null;

    // The organisers corrected the name themselves: theirs stays, the captain changes it no more
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $nameCorrectedAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionTeamRegistration $registration,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $participant,
        // Picked from the suggestions and asked in their bell; until they answer they are a name like any other
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $askedPlayer = null,
        // Also when they were not asked after all, so that the captain never learns of a block
        #[Immutable]
        #[Column(options: ['default' => false])]
        public bool $isPicked = false,
    ) {
        if ($askedPlayer !== null) {
            $this->whoWasPickedMayBeTold();
        }
    }

    /**
     * Whoever was picked hears of it in their bell, or of a place that is gone no more (TellNamedTeammates). Asked of the place, as
     * the captain's own row may have nothing to write, and then nobody would be told
     */
    public function whoWasPickedMayBeTold(): void
    {
        $this->recordThat(new RegistrationPlacesChanged($this->participant->competition->id->toString()));
    }

    /** Only the name: whose place it is stays, and so does their link */
    public function rename(string $name, DateTimeImmutable $at): void
    {
        $this->participant->updateName($name);
        $this->renamedAt = $at;
    }

    public function nameIsCorrected(DateTimeImmutable $at): void
    {
        $this->nameCorrectedAt = $at;
    }

    /** A picked name came from the account that was picked, and one that was deleted for good (hidden-names.md) never comes back */
    public function takesAnotherName(): bool
    {
        return $this->isPicked === false && $this->nameCorrectedAt === null && $this->participant->isNameDeleted() === false;
    }
}
