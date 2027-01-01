<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\ParticipantEmail;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestion;

/**
 * A registration without an account (docs/features/competitions-management/registration.md "Without an account"): the
 * address it was made with and the personal link sent there. Until the link is confirmed nothing else of the event knows
 * about it - no participant, no place, no wait. The site writes only to this address; the one the organiser sees
 * (CompetitionParticipant::$email) is a copy they may change, and it proves nothing.
 */
#[Entity]
#[Index(columns: ['competition_id', 'email'])]
class GuestRegistration
{
    // How long the e-mailed link can be confirmed
    public const int CONFIRM_WITHIN_HOURS = 24;

    // One address, one family: people registered with it at one event
    public const int MAX_PEOPLE_PER_ADDRESS = 8;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[OneToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|CompetitionParticipant $participant = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $confirmedAt = null;

    /** SHA-256 of the token in the personal link (GuestRegistrationLinks) - null: no e-mail carried one yet */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 64, unique: true, nullable: true)]
    public null|string $tokenHash = null;

    /** Ticked in the form (CompetitionParticipant::$privacyTickedAt), until the confirmation */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $privacyTickedAt = null;

    /** Asked for in the form, until the confirmation hands it to the participant */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 32, nullable: true)]
    public null|string $phone = null;

    /** @var null|array<string, array{text: string, options: list<string>, people: list<string>, unknown?: true}> to the organiser's own questions (RegistrationOwnAnswers), until the confirmation */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public null|array $ownAnswers = null;

    /** @var null|array<string, array{text: string, options: list<string>, people: list<string>, unknown?: true}> round id => the name of the pair or team and who else is in it (RegistrationAnswers::$teams), until the confirmation: before it none of them is anybody at the event */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public null|array $teams = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public string $name,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $country,
        // Canonical (ParticipantEmail)
        #[Immutable]
        #[Column(length: ParticipantEmail::MAX_LENGTH)]
        public string $email,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 5)]
        public string $locale,
        /** @var list<string> the rounds asked for, until the confirmation */
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $roundIds,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: UuidType::NAME, nullable: true)]
        public null|UuidInterface $divisionId,
        // When the person last asked - the link counts from here
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $requestedAt,
    ) {
    }

    /**
     * The form sent again before the confirmation: the same link, counted from now, with what was asked for this time
     *
     * @param list<string> $roundIds
     */
    public function askAgain(string $name, null|string $country, string $locale, array $roundIds, null|UuidInterface $divisionId, DateTimeImmutable $now): void
    {
        $this->name = $name;
        $this->country = $country;
        $this->locale = $locale;
        $this->roundIds = $roundIds;
        $this->divisionId = $divisionId;
        $this->requestedAt = $now;
    }

    /** What they answered in the form (RegistrationQuestions) */
    public function answer(RegistrationAnswers $answers, DateTimeImmutable $now): void
    {
        $this->privacyTickedAt = $answers->privacyTicked ? $now : null;
        $this->phone = $answers->phoneNumber();
        $this->ownAnswers = $answers->ownAnswers->toStored();
        $this->teams = $answers->teams->toStored();
    }

    public function answers(): RegistrationAnswers
    {
        return new RegistrationAnswers($this->privacyTickedAt !== null, $this->phone ?? '', RegistrationOwnAnswers::fromStored($this->ownAnswers), RegistrationOwnAnswers::fromStored($this->teams));
    }

    /**
     * The name of somebody written down here was deleted for good (hidden-names.md "Deleting a name"): the confirmation would take it
     * along, to the pair or team and to the answers
     *
     * @param \Closure(string): string $withoutName the text with the name replaced
     */
    public function deleteNameOfSomebodyElse(\Closure $withoutName): void
    {
        $this->teams = $this->teams === null ? null : array_map(
            static fn (array $team): array => [...$team, 'text' => mb_substr($withoutName($team['text']), 0, RegistrationQuestion::TEAM_NAME_MAX_LENGTH), 'people' => array_map($withoutName, $team['people'])],
            $this->teams,
        );
        $this->ownAnswers = $this->ownAnswers === null ? null : array_map(
            static fn (array $answer): array => [...$answer, 'people' => array_map($withoutName, $answer['people'])],
            $this->ownAnswers,
        );
    }

    public function openWith(string $tokenHash): void
    {
        $this->tokenHash = $tokenHash;
    }

    public function confirm(CompetitionParticipant $participant, DateTimeImmutable $now): void
    {
        $this->participant = $participant;
        $this->confirmedAt = $now;
        $this->roundIds = [];
        $this->divisionId = null;
        $this->privacyTickedAt = null;
        $this->phone = null;
        $this->ownAnswers = null;
        $this->teams = null;
    }

    public function rename(string $name, null|string $country): void
    {
        $this->name = $name;
        $this->country = $country;
    }

    public function isConfirmed(): bool
    {
        return $this->participant !== null;
    }

    /** Not confirmed in time - dead whether or not the clean-up deleted it already */
    public function isExpired(DateTimeImmutable $now): bool
    {
        return $this->isConfirmed() === false
            && $this->requestedAt <= $now->modify(sprintf('-%d hours', self::CONFIRM_WITHIN_HOURS));
    }

    public function expiresAt(): DateTimeImmutable
    {
        return $this->requestedAt->modify(sprintf('+%d hours', self::CONFIRM_WITHIN_HOURS));
    }

    /** The same person on the same address - capitals and spaces do not make another one */
    public function isOf(string $name): bool
    {
        return mb_strtolower($this->name) === mb_strtolower($name);
    }
}
