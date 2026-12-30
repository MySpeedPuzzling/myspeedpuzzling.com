<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OrderBy;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;

/**
 * What somebody answered to an organiser's own question - personal data only the person and the event's organisers see
 * (registration.md "Own questions", RegistrationAnswersCoverageTest). No answer is no row; a row without content is "I don't know yet". Written
 * through CompetitionParticipant::answerOwnQuestion().
 */
#[Entity]
#[UniqueConstraint(name: 'competition_registration_answer_unique', columns: ['question_id', 'participant_id'])]
class CompetitionRegistrationAnswer implements EntityWithEvents
{
    use HasEvents;

    /** The words, a number, `yes` / `no`, or the name of the pair or team */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $text = null;

    /** @var list<string> */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
    public array $optionIds = [];

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $answeredAt;

    /** @var Collection<int, CompetitionRegistrationNamedPuzzler> */
    #[OneToMany(targetEntity: CompetitionRegistrationNamedPuzzler::class, mappedBy: 'answer', cascade: ['persist'], orphanRemoval: true)]
    #[OrderBy(['position' => 'ASC'])]
    public Collection $namedPuzzlers;

    /**
     * @param array<string, Player> $players the people named in the answer who have an account, by id
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRegistrationQuestion $question,
        #[Immutable]
        #[ManyToOne(inversedBy: 'ownRegistrationAnswers')]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $participant,
        RegistrationOwnAnswer $answer,
        DateTimeImmutable $answeredAt,
        array $players = [],
    ) {
        $this->namedPuzzlers = new ArrayCollection();
        $this->change($answer, $answeredAt, $players);
    }

    /**
     * @param array<string, Player> $players by id, those newly picked - whoever is named already is known
     */
    public function change(RegistrationOwnAnswer $answer, DateTimeImmutable $at, array $players = []): void
    {
        $this->text = $answer->text === '' ? null : $answer->text;
        $this->optionIds = $answer->optionIds;
        $this->answeredAt = $at;

        if ($answer->namesTheSame($this->answer()) === false) {
            $this->whomItNamedIsNamedNoMore();
            $players += $this->namedPlayers();
            $this->namedPuzzlers->clear();

            foreach ($answer->people as $position => $person) {
                $this->namedPuzzlers->add(new CompetitionRegistrationNamedPuzzler(Uuid::uuid7(), $this, $position, $person->name, $players[$person->playerId ?? ''] ?? null));
            }
        } elseif ($this->namedPlayers() !== []) {
            // An answer from before anybody was told rings once it is changed, whatever changed in it (TellNamedTeammates)
            $this->recordThat(new RegistrationPlacesChanged($this->participant->competition->id->toString()));
        }
    }

    /** A line in somebody's bell about it is taken back while they have not read it (TellNamedTeammates) */
    public function whomItNamedIsNamedNoMore(): void
    {
        foreach ($this->namedPuzzlers as $named) {
            $named->isNamedNoMore();
        }
    }

    /** The same person goes on with another row of theirs at the event */
    public function copyTo(CompetitionParticipant $participant): self
    {
        return new self(Uuid::uuid7(), $this->question, $participant, $this->answer(), $this->answeredAt, $this->namedPlayers());
    }

    /** Written over: the row it stands on is somebody else's from now on */
    public function becomeSameAs(self $other): void
    {
        $this->change($other->answer(), $other->answeredAt, $other->namedPlayers());
    }

    public function answer(): RegistrationOwnAnswer
    {
        $answer = new RegistrationOwnAnswer(
            $this->text ?? '',
            $this->optionIds,
            array_values($this->namedPuzzlers->map(static fn (CompetitionRegistrationNamedPuzzler $named): RegistrationNamedPerson => new RegistrationNamedPerson($named->name, $named->player?->id->toString()))->toArray()),
        );

        return $answer->isOpen() ? new RegistrationOwnAnswer(isNotKnownYet: true) : $answer;
    }

    /**
     * @return array<string, Player> by id
     */
    private function namedPlayers(): array
    {
        $players = [];

        foreach ($this->namedPuzzlers as $named) {
            if ($named->player !== null) {
                $players[$named->player->id->toString()] = $named->player;
            }
        }

        return $players;
    }
}
