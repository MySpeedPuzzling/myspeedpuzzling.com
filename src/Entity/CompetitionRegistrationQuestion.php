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
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOption;
use SpeedPuzzling\Web\Value\RegistrationQuestionOptionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionPreset;
use SpeedPuzzling\Web\Value\RegistrationQuestionRound;

/**
 * A question the organiser adds to the registration of their event (docs/features/competitions-management/registration.md
 * "Own questions"). Its rules are in RegistrationQuestion.
 */
#[Entity]
class CompetitionRegistrationQuestion
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: RegistrationQuestion::LABEL_MAX_LENGTH, nullable: true)]
    public null|string $label = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: RegistrationQuestion::HELP_MAX_LENGTH, nullable: true)]
    public null|string $help = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $isRequired = false;

    /** Where it has to be answered, "I don't know yet" is an answer - off where the organiser needs it at once */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => true])]
    public bool $mayStayOpen = true;

    /** @var list<array{id: string, label: string, aside?: bool}> RegistrationQuestionOption::toStored(), in the organiser's order */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
    public array $options = [];

    /** How many people can be named - null: not asked for people, or as many as the rounds' pairs and teams have */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $maxPeople = null;

    /** The highest number that can be answered - null: as high as any (RegistrationQuestion::NUMBER_MAX) */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $maxNumber = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $asksTeamName = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $asksPeople = false;

    /** Not everybody at the event - a flag, so that deleting its last round makes it ask nobody, not everybody */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $onlyChosenRounds = false;

    /** Not asked any more, the answers stay readable */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $putAsideAt = null;

    /** @var Collection<int, CompetitionRegistrationQuestionRound> */
    #[OneToMany(targetEntity: CompetitionRegistrationQuestionRound::class, mappedBy: 'question', cascade: ['persist'], orphanRemoval: true)]
    public Collection $rounds;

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
        #[Column(length: 20, enumType: RegistrationQuestionKind::class)]
        public RegistrationQuestionKind $kind,
        #[Immutable]
        #[Column(length: 20, nullable: true, enumType: RegistrationQuestionPreset::class)]
        public null|RegistrationQuestionPreset $preset,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT)]
        public int $position,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
        $this->rounds = new ArrayCollection();
    }

    /**
     * What the organiser wrote, checked by RegistrationQuestionDraft::problems() before
     *
     * @param list<CompetitionRound> $rounds
     * @param list<string> $chosenOptionIds options somebody chose: left out by the organiser they are only put aside
     */
    public function change(RegistrationQuestionDraft $draft, array $rounds, array $chosenOptionIds = []): void
    {
        $this->label = $draft->label;
        $this->help = $draft->help;
        $this->isRequired = $draft->isRequired && $this->kind->mayHaveToBeAnswered();
        $this->mayStayOpen = $draft->mayStayOpen;
        $this->maxPeople = $this->kind === RegistrationQuestionKind::People ? $draft->maxPeople : null;
        $this->maxNumber = $this->kind === RegistrationQuestionKind::Number ? $draft->maxNumber : null;
        $this->asksTeamName = $this->kind === RegistrationQuestionKind::PairOrTeam && $draft->asksTeamName;
        $this->asksPeople = $this->kind === RegistrationQuestionKind::PairOrTeam && $draft->asksPeople;
        $this->onlyChosenRounds = $draft->onlyChosenRounds || $this->kind->alwaysNamesItsRounds();
        $this->options = $this->kind->hasOptions() ? $this->optionsAfter($draft, $chosenOptionIds) : [];
        $this->askInRounds($this->onlyChosenRounds ? $rounds : []);
    }

    /**
     * How many options change() would leave, with those put aside
     *
     * @param list<string> $chosenOptionIds
     */
    public function countOptionsAfter(RegistrationQuestionDraft $draft, array $chosenOptionIds): int
    {
        return count($this->optionsAfter($draft, $chosenOptionIds));
    }

    /**
     * @param array<self> $questions
     */
    public static function positionAfter(array $questions): int
    {
        return $questions === [] ? 0 : max(array_map(static fn (self $question): int => $question->position, $questions)) + 1;
    }

    /** The round is another event's from now on (MoveRoundToCompetition) - a deleted one goes by the foreign key */
    public function forgetRound(CompetitionRound $round): void
    {
        $this->askInRounds(array_values(array_filter($this->askedRounds(), static fn (CompetitionRound $asked): bool => $asked !== $round)));
    }

    public function moveTo(int $position): void
    {
        $this->position = $position;
    }

    public function putAside(DateTimeImmutable $at): void
    {
        $this->putAsideAt ??= $at;
    }

    /** Asked again, after the others */
    public function bringBack(int $position): void
    {
        $this->putAsideAt = null;
        $this->position = $position;
    }

    public function isAside(): bool
    {
        return $this->putAsideAt !== null;
    }

    /**
     * The same question at a copy of the event (DuplicateCompetition), in the copies of its rounds. Options put aside stay
     * behind: nobody at the copy chose them.
     *
     * @param list<CompetitionRound> $rounds
     */
    public function copyTo(UuidInterface $id, Competition $competition, array $rounds, DateTimeImmutable $now): self
    {
        $copy = new self($id, $competition, $this->kind, $this->preset, $this->position, $now);
        $copy->label = $this->label;
        $copy->help = $this->help;
        $copy->isRequired = $this->isRequired;
        $copy->mayStayOpen = $this->mayStayOpen;
        $copy->maxPeople = $this->maxPeople;
        $copy->maxNumber = $this->maxNumber;
        $copy->asksTeamName = $this->asksTeamName;
        $copy->asksPeople = $this->asksPeople;
        $copy->onlyChosenRounds = $this->onlyChosenRounds;
        $copy->options = array_map(static fn (RegistrationQuestionOption $option): array => $option->toStored(), $this->question()->offeredOptions());
        $copy->askInRounds($rounds);

        return $copy;
    }

    public function question(): RegistrationQuestion
    {
        $rounds = RegistrationQuestion::roundsThatCount($this->kind, array_map(static fn (CompetitionRound $round): RegistrationQuestionRound => new RegistrationQuestionRound(
            $round->id->toString(),
            $round->name,
            $round->generatedName,
            $round->category,
            $round->expectedTeamSize(),
            $round->registersWholeTeams,
        ), $this->askedRounds()));

        return new RegistrationQuestion(
            id: $this->id->toString(),
            kind: $this->kind,
            label: $this->label,
            help: $this->help,
            isRequired: $this->isRequired,
            options: array_map(RegistrationQuestionOption::fromStored(...), $this->options),
            maxPeople: $this->kind === RegistrationQuestionKind::PairOrTeam ? RegistrationQuestion::partnersIn($rounds) : $this->maxPeople ?? 0,
            asksTeamName: $this->asksTeamName,
            asksPeople: $this->asksPeople,
            onlyChosenRounds: $this->onlyChosenRounds,
            roundIds: array_map(static fn (RegistrationQuestionRound $round): string => $round->id, $rounds),
            isAside: $this->isAside(),
            preset: $this->preset,
            mayStayOpen: $this->mayStayOpen,
            maxNumber: $this->maxNumber,
        );
    }

    /**
     * @return list<CompetitionRound>
     */
    private function askedRounds(): array
    {
        return array_values($this->rounds->map(static fn (CompetitionRegistrationQuestionRound $asked): CompetitionRound => $asked->round)->toArray());
    }

    /**
     * An option keeps its id when it is renamed, so the answers follow; a new one gets its id here, whatever was sent - or is
     * the one of the same name that was left out or put aside before. One left out is put aside when somebody chose it, else it is gone.
     *
     * @param list<string> $chosenOptionIds
     *
     * @return list<array{id: string, label: string, aside: bool}>
     */
    private function optionsAfter(RegistrationQuestionDraft $draft, array $chosenOptionIds): array
    {
        $left = array_column($this->options, null, 'id');
        $sent = array_map(static fn (RegistrationQuestionOptionDraft $option): null|string => $option->id, $draft->options);
        $options = [];

        foreach ($draft->options as $option) {
            $id = $option->id !== null && isset($left[$option->id])
                ? $option->id
                : array_find_key($left, static fn (array $one, string $id): bool => in_array($id, $sent, true) === false && mb_strtolower($one['label']) === mb_strtolower($option->label));
            $id ??= Uuid::uuid7()->toString();
            unset($left[$id]);
            $options[] = new RegistrationQuestionOption($id, $option->label)->toStored();
        }

        foreach ($left as $id => $option) {
            if (in_array($id, $chosenOptionIds, true)) {
                $options[] = new RegistrationQuestionOption($id, $option['label'], isAside: true)->toStored();
            }
        }

        return $options;
    }

    /**
     * Row by row, never all out and in again: Doctrine inserts before it deletes, and a round stands here once
     *
     * @param list<CompetitionRound> $rounds
     */
    private function askInRounds(array $rounds): void
    {
        foreach ($this->rounds->toArray() as $asked) {
            if (in_array($asked->round, $rounds, true) === false) {
                $this->rounds->removeElement($asked);
            }
        }

        foreach ($rounds as $round) {
            if ($this->rounds->exists(static fn (int $key, CompetitionRegistrationQuestionRound $asked): bool => $asked->round === $round) === false) {
                $this->rounds->add(new CompetitionRegistrationQuestionRound(Uuid::uuid7(), $this, $round));
            }
        }
    }
}
