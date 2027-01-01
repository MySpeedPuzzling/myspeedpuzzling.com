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
use SpeedPuzzling\Web\Value\TeammateToRegister;
use SpeedPuzzling\Web\Value\TeamToRegister;

/**
 * A pair or team registered by one person, in a round where that is how people register (CompetitionRound::
 * $registersWholeTeams; docs/features/competitions-management/registration.md "One person registers the whole pair or
 * team"). It holds what belongs to the team and to nobody in it: how many places it takes, that it is paid, who looks after
 * it. While it waits it keeps the names written down - they are nobody on the event's lists before the team has its places.
 *
 * Its turn in the queue is the captain's own (CompetitionRoundRegistration::$waitingSince), so one waiting team is one in the
 * queue. A team is registered while somebody is in it: TeamRegistrations ends the registration with the last one.
 */
#[Entity]
#[UniqueConstraint(name: 'competition_team_registration_captain_unique', columns: ['round_id', 'captain_id'])]
class CompetitionTeamRegistration
{
    // Null = it waits, or the turn rests under a place the captain got another way
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[OneToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|CompetitionTeam $team = null;

    // Only while there is no team to carry it
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: CompetitionTeam::NAME_MAX_LENGTH, nullable: true)]
    public null|string $teamName = null;

    /** @var list<array{name: string, player: null|string, picked: bool}> who was written down (TeammateToRegister), only while there is no team */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB)]
    public array $teammates = [];

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $paidAt = null;

    // Its people changed the name: the organisers see it among what changed
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $renamedAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
        // Null = the organisers look after it: they put the team together, or its captain left and nobody else took their place
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionParticipant $captain,
        // Taken as a whole, whether everybody is known or not. 0 = a team the organisers put together: nobody more is awaited
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $places,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $registeredAt,
    ) {
    }

    /** What the captain wrote down, until the team has its places */
    public function writeDown(TeamToRegister $team): void
    {
        $this->teamName = $team->name;
        $this->teammates = array_map(static fn (TeammateToRegister $teammate): array => $teammate->toArray(), $team->teammates);
    }

    public function writtenDown(): TeamToRegister
    {
        return new TeamToRegister($this->teamName, array_map(TeammateToRegister::fromArray(...), $this->teammates));
    }

    /**
     * Somebody's name was deleted for good (hidden-names.md "Deleting a name")
     *
     * @param \Closure(string): string $withoutName the text with the name replaced
     */
    public function deleteName(\Closure $withoutName): void
    {
        $this->teamName = $this->teamName !== null ? mb_substr($withoutName($this->teamName), 0, CompetitionTeam::NAME_MAX_LENGTH) : null;
        $this->teammates = array_map(static fn (array $teammate): array => [...$teammate, 'name' => $withoutName($teammate['name'])], $this->teammates);
    }

    /** It has its places: from now on the team carries its name, and the people are people of the event */
    public function takesPlacesAs(CompetitionTeam $team): void
    {
        $this->team = $team;
        $this->teamName = null;
        $this->teammates = [];
    }

    public function rename(null|string $name, DateTimeImmutable $at): void
    {
        assert($this->team !== null);
        $this->team->rename($name);
        $this->renamedAt = $at;
    }

    public function isLedBy(null|CompetitionParticipant $captain): void
    {
        $this->captain = $captain;
    }

    public function pay(DateTimeImmutable $at): void
    {
        $this->paidAt ??= $at;
    }

    public function takePaymentBack(): void
    {
        $this->paidAt = null;
    }

    /** As it was before the organiser's yes that they take back (ApprovalUndo) */
    public function goBackTo(null|CompetitionParticipant $captain, null|DateTimeImmutable $paidAt): void
    {
        $this->captain = $captain;
        $this->paidAt = $paidAt;
    }
}
