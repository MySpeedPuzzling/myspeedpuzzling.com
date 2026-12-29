<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\JoinTable;
use Doctrine\ORM\Mapping\ManyToMany;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Table;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use LogicException;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Events\SeriesEditionsChanged;
use SpeedPuzzling\Web\Exceptions\OrganizationOnEdition;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Value\LoungeOpens;
use SpeedPuzzling\Web\Value\CompetitorPageSettings;
use SpeedPuzzling\Web\Value\DuplicateDateShift;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\ParticipantClaimPolicy;
use SpeedPuzzling\Web\Value\ParticipantNameOrder;
use SpeedPuzzling\Web\Value\ParticipantNames\ParticipantNamesSetting;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;
use SpeedPuzzling\Web\Value\QrTagMode;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RegistrationDivisionQuestion;
use SpeedPuzzling\Web\Value\RegistrationPhoneQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;

/**
 * An edition records SeriesEditionsChanged whenever a change can move its series' picks between editions - created,
 * moved, its days changed, published / unpublished / rejected, removed (docs/features/events-page/
 * high-frequency-series.md "Where the rule runs and when it reconciles"). A one-time event records nothing.
 */
#[Entity]
#[Table]
#[UniqueConstraint(columns: ['series_id', 'slug'])]
class Competition implements EntityWithEvents
{
    use HasEvents;

    /**
     * When it entered the approval queue (docs/features/organizations/README.md "Approval"): created published, first
     * published, approved, or created or published by an admin or the internal API. The admins' "submitted" e-mail
     * goes out only while it is null, so going back to draft and publishing again never e-mails them twice. Rows from
     * before the column are null.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $submittedAt = null;

    /**
     * The zone the registration window was typed in (an IANA zone, like competition_round.timezone) - the settings page
     * shows the window in it again, the event page names it. Null until the organiser saves registration settings.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $registrationTimezone = null;

    /**
     * People choose their rounds (docs/features/competitions-management/registration.md "Per round") - counts only while
     * registration is managed: takesRegistrationsByRound()
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $registrationByRound = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 10, enumType: RegistrationDivisionQuestion::class, options: ['default' => 'off'])]
    public RegistrationDivisionQuestion $registrationDivisionQuestion = RegistrationDivisionQuestion::Off;

    /**
     * "Allow registration without an account" (registration.md "Without an account") - read only while registration is
     * managed: takesGuestRegistrations()
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $registrationWithoutAccount = false;

    /**
     * The organiser's own words about what they do with the data, or the address of a page with them (registration.md
     * "Who gets my data?") - null = only the site's own lines are shown
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $registrationPrivacyText = null;

    /** Whoever registers ticks that they have read it - only together with a text (RegistrationQuestions) */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $registrationPrivacyTick = false;

    /** "Phone number" (registration.md) */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 10, enumType: RegistrationPhoneQuestion::class, options: ['default' => 'off'])]
    public RegistrationPhoneQuestion $registrationPhoneQuestion = RegistrationPhoneQuestion::Off;

    /**
     * The registration has questions of the organiser's own, asked or put aside (registration.md "Own questions"): without
     * it nothing looks for a question or an answer. Kept by the handlers that add, delete and copy them.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $registrationHasOwnQuestions = false;

    /** The last day people can change their answers to them - null: until the event begins */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $registrationAnswersUntil = null;

    /**
     * Competitor pages & QR (docs/features/competitions-management/toolkit/B-qr-competitor-page.md §2) - the defaults
     * are the behaviour before the toolkit; changeCompetitorPageSettings() / competitorPageSettings().
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $competitorPages = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(name: 'competitor_pages_live_results', options: ['default' => false])]
    public bool $competitorPagesLiveResults = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $timeProposals = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, nullable: true, enumType: QrTagMode::class)]
    public null|QrTagMode $qrTagMode = null;

    /**
     * What a claim from a name does here (docs/features/competitions-management/participant-linking.md D3, §3.2) - null =
     * automatic, participantClaimPolicy() resolves it; changeParticipantClaimPolicy().
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 20, nullable: true, enumType: ParticipantClaimPolicy::class)]
    public null|ParticipantClaimPolicy $participantClaims = null;

    /**
     * How public pages show the participants' names (docs/features/competitions-management/participant-names-privacy.md):
     * null = full names; changeParticipantNames() / participantNamesSetting().
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 20, nullable: true, enumType: ParticipantNamesShown::class)]
    public null|ParticipantNamesShown $participantNames = null;

    /** Which word of the organiser's names is the last name - null = "First Last" */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 20, nullable: true, enumType: ParticipantNameOrder::class)]
    public null|ParticipantNameOrder $participantNameOrder = null;

    /**
     * The event's join link of an online competition (OnlineToken format, docs/features/online-competitions/
     * join-link.md §2, §3.4): who holds it may join the rounds that offer joining - the token is the right. Null = no
     * join link; assignOnlineJoinToken() again = a new link, the old one stops working at once.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 32, unique: true, nullable: true)]
    public null|string $onlineJoinToken = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $onlineJoinTokenCreatedAt = null;

    /**
     * The online venue's door for this event (VenueDoorPolicy::toArray(), docs/features/online-competitions/venue.md §3
     * "As built: the door") - null = the venue's own. Read through onlineDoor().
     *
     * @var null|array<string, mixed>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(name: 'online_door', type: Types::JSONB, nullable: true)]
    public null|array $onlineDoorSettings = null;

    /**
     * When the lounge of its online days opens (docs/features/online-competitions/venue-parts.md §4 "As built: when it
     * opens") - null = never chosen: with the first round's start. Read through loungeOpens().
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, nullable: true, enumType: LoungeOpens::class)]
    public null|LoungeOpens $onlineLoungeOpens = null;

    /**
     * @param Collection<int, Player> $maintainers
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Column]
        public string $name,
        #[Column(nullable: true)]
        public null|string $slug,
        #[Column(nullable: true)]
        public null|string $shortcut,
        #[Column(nullable: true)]
        public null|string $logo,
        #[Column(type: Types::TEXT, nullable: true)]
        public null|string $description,
        #[Column(nullable: true)]
        public null|string $link,
        #[Column(nullable: true)]
        public null|string $registrationLink,
        #[Column(nullable: true)]
        public null|string $resultsLink,
        #[Column(nullable: true)]
        public null|string $location,
        #[Column(nullable: true)]
        public null|string $locationCountryCode,
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $dateFrom,
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $dateTo,
        #[ManyToOne]
        public null|Tag $tag,
        #[Column(options: ['default' => false])]
        public bool $isOnline = false,
        #[ManyToOne]
        public null|CompetitionSeries $series = null,
        #[Immutable]
        #[ManyToOne]
        public null|Player $addedByPlayer = null,
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $approvedAt = null,
        #[ManyToOne]
        public null|Player $approvedByPlayer = null,
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $rejectedAt = null,
        #[ManyToOne]
        public null|Player $rejectedByPlayer = null,
        #[Column(type: Types::TEXT, nullable: true)]
        public null|string $rejectionReason = null,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $createdAt = null,
        /**
         * @var Collection<int, Player>
         */
        #[ManyToMany(targetEntity: Player::class)]
        #[JoinTable(name: 'competition_maintainer')]
        public Collection $maintainers = new ArrayCollection(),
        #[Column(options: ['default' => false])]
        public bool $registrationManaged = false,
        #[Column(nullable: true)]
        public null|int $capacity = null,
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $registrationOpensAt = null,
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $registrationClosesAt = null,
        #[Column(nullable: true)]
        public null|string $entryFeeText = null,
        #[Column(type: Types::TEXT, nullable: true)]
        public null|string $paymentInstructions = null,
        // One-time events only (docs/features/organizations/README.md): an edition belongs to its series' organization
        // and never has its own - assignOrganization()
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Organization $organization = null,
        // Only its team sees a draft (IsCompetitionPubliclyVisible) - publish() / unpublish()
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => false])]
        public bool $isDraft = false,
        // "Who can enter" ("Members of the club", "18+") - an edition without its own shows its series' -
        // changeEligibility()
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 120, nullable: true)]
        public null|string $eligibility = null,
        // What kind of event (EventTypes), optional: [] = not set - an edition shows its series' - changeEventTypes()
        /** @var list<string> */
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSONB, options: ['default' => '[]'])]
        public array $eventTypes = [],
    ) {
        if ($series !== null && $organization !== null) {
            throw new OrganizationOnEdition();
        }

        $this->locationCountryCode = self::normalizeCountryCode($locationCountryCode);

        $this->recordSeriesEditionsChanged();
    }

    /**
     * Moves a one-time event into an organization (or out of it, null). The caller checks who may
     * (AssignEventToOrganization) and runs OrganizationApprovalPolicy afterwards.
     *
     * @throws OrganizationOnEdition
     */
    public function assignOrganization(null|Organization $organization): void
    {
        if ($organization !== null && $this->series !== null) {
            throw new OrganizationOnEdition();
        }

        $this->organization = $organization;
    }

    public function publish(): void
    {
        $wasVisible = $this->isEditionPubliclyVisible();
        $this->isDraft = false;
        $this->recordSeriesEditionsChangedUnless($wasVisible);
    }

    public function unpublish(): void
    {
        $wasVisible = $this->isEditionPubliclyVisible();
        $this->isDraft = true;
        $this->recordSeriesEditionsChangedUnless($wasVisible);
    }

    /**
     * Call right before removing it (DeleteCompetitionHandler) - its series' picks matched to it are re-matched after
     * the flush.
     */
    public function recordRemoval(): void
    {
        $this->recordSeriesEditionsChanged();
    }

    /**
     * Hidden as a draft: its own flag, or its series is a draft
     */
    public function isHiddenAsDraft(): bool
    {
        return $this->isDraft || ($this->series !== null && $this->series->isDraft);
    }

    /**
     * The PHP mirror of IsCompetitionPubliclyVisible::SQL_CONDITION - for handlers deciding before the flush
     * (VisibilityParityTest keeps them equal)
     */
    public function isPubliclyVisible(): bool
    {
        if ($this->rejectedAt !== null || $this->isDraft) {
            return false;
        }

        if ($this->series === null) {
            return $this->approvedAt !== null;
        }

        return $this->series->isPubliclyVisible();
    }

    public function changeEligibility(null|string $eligibility): void
    {
        $this->eligibility = $eligibility;
    }

    /**
     * An edition's types equal to its series' are stored as not set, so it keeps following its series
     */
    public function changeEventTypes(null|EventTypes $types): void
    {
        $this->eventTypes = $this->series !== null && EventTypes::same($types, $this->series->eventTypes())
            ? []
            : EventTypes::toStoredOrEmpty($types);
    }

    /**
     * Its own, else its series' - null when none is set
     */
    public function eventTypes(): null|EventTypes
    {
        return EventTypes::fromStored($this->eventTypes) ?? $this->series?->eventTypes();
    }

    /**
     * Moves an edition to another series (MoveEventToSeries). The caller checks the slug is free in the target. A
     * place equal to the old series' (copied when the edition was added) takes the target's; a place the organiser
     * changed stays (docs/features/organizations/README.md, P21). Online follows the target series.
     */
    public function moveToSeries(CompetitionSeries $target, string $slug): void
    {
        $oldSeries = $this->series;

        if ($oldSeries === null) {
            throw new LogicException('Only an edition moves to another series.');
        }

        if ($this->location === $oldSeries->location) {
            $this->location = $target->location;
        }

        if ($this->locationCountryCode === $oldSeries->locationCountryCode) {
            $this->locationCountryCode = $target->locationCountryCode;
        }

        $this->series = $target;
        $this->slug = $slug;
        $this->isOnline = $target->isOnline;

        // Picks of both series may move: the old series lost an edition, the new one gained it
        $this->recordThat(new SeriesEditionsChanged($oldSeries->id));
        $this->recordThat(new SeriesEditionsChanged($target->id));
    }

    /**
     * A one-time event becomes a date of a series (MoveEventToSeries). The caller checks the slug is free in the series.
     * What belongs to the whole is the series' from now on: its organization, its approval and whether it is online. The
     * event's own draft flag stays - a draft never becomes public by the move. Its place stays too, unless it has none or
     * goes from in person to online or back; its maintainers keep editing this one date.
     */
    public function becomeEditionOf(CompetitionSeries $series, string $slug): void
    {
        if ($this->series !== null) {
            throw new LogicException('An edition moves to another series with moveToSeries().');
        }

        // The place and its country are one fact - never the event's country with the series' town
        $hasNoPlace = $this->location === null && ($this->locationCountryCode === null || $this->locationCountryCode === $series->locationCountryCode);

        if ($this->isOnline !== $series->isOnline || $hasNoPlace) {
            $this->location = $series->location;
            $this->locationCountryCode = $series->locationCountryCode;
        }

        $types = $this->eventTypes();
        $this->assignOrganization(null);
        $this->series = $series;
        $this->slug = $slug;
        $this->isOnline = $series->isOnline;
        // The same kinds as the series' are not repeated - the event follows its series
        $this->changeEventTypes($types);
        $this->approvedAt = null;
        $this->approvedByPlayer = null;

        $this->recordSeriesEditionsChanged();
    }

    public function approve(Player $approvedBy, DateTimeImmutable $approvedAt): void
    {
        $this->approvedAt = $approvedAt;
        $this->approvedByPlayer = $approvedBy;
        // An approved item is past the queue - publishing it later e-mails nobody
        $this->markSubmitted($approvedAt);
    }

    /**
     * It entered the approval queue (or skipped it) - kept at the first time
     */
    public function markSubmitted(DateTimeImmutable $submittedAt): void
    {
        $this->submittedAt ??= $submittedAt;
    }

    public function reject(Player $rejectedBy, DateTimeImmutable $rejectedAt, string $reason): void
    {
        $wasVisible = $this->isEditionPubliclyVisible();

        $this->rejectedAt = $rejectedAt;
        $this->rejectedByPlayer = $rejectedBy;
        $this->rejectionReason = $reason;

        $this->recordSeriesEditionsChangedUnless($wasVisible);
    }

    public function isApproved(): bool
    {
        return $this->approvedAt !== null;
    }

    public function isRejected(): bool
    {
        return $this->rejectedAt !== null;
    }

    public function edit(
        string $name,
        null|string $slug,
        null|string $shortcut,
        null|string $logo,
        null|string $description,
        null|string $link,
        null|string $registrationLink,
        null|string $resultsLink,
        null|string $location,
        null|string $locationCountryCode,
        null|DateTimeImmutable $dateFrom,
        null|DateTimeImmutable $dateTo,
        bool $isOnline,
    ): void {
        // The days decide the date matching of series picks - a time of day typed differently changes nothing
        $daysChanged = $this->dateFrom?->format('Y-m-d') !== $dateFrom?->format('Y-m-d')
            || $this->dateTo?->format('Y-m-d') !== $dateTo?->format('Y-m-d');

        $this->name = $name;
        $this->slug = $slug;
        $this->shortcut = $shortcut;
        $this->logo = $logo;
        $this->description = $description;
        $this->link = $link;
        $this->registrationLink = $registrationLink;
        $this->resultsLink = $resultsLink;
        $this->location = $location;
        $this->locationCountryCode = self::normalizeCountryCode($locationCountryCode);
        $this->dateFrom = $dateFrom;
        $this->dateTo = $dateTo;
        $this->isOnline = $isOnline;

        if ($daysChanged) {
            $this->recordSeriesEditionsChanged();
        }
    }

    /**
     * Managed registration (docs/features/competitions-management/registration.md). The external registration link is
     * kept as it is: hidden while registration is managed, back when it is switched off. Instants are UTC, typed in
     * $timezone on the settings page.
     */
    public function changeRegistrationSettings(
        bool $registrationManaged,
        null|int $capacity,
        null|DateTimeImmutable $registrationOpensAt,
        null|DateTimeImmutable $registrationClosesAt,
        string $timezone,
        null|string $entryFeeText,
        null|string $paymentInstructions,
    ): void {
        $this->registrationManaged = $registrationManaged;
        $this->capacity = $capacity;
        $this->registrationOpensAt = $registrationOpensAt;
        $this->registrationClosesAt = $registrationClosesAt;
        $this->registrationTimezone = $timezone;
        $this->entryFeeText = $entryFeeText;
        $this->paymentInstructions = $paymentInstructions;
    }

    public function changeRegistrationByRound(bool $byRound, RegistrationDivisionQuestion $divisionQuestion): void
    {
        $this->registrationByRound = $byRound;
        $this->registrationDivisionQuestion = $divisionQuestion;
    }

    public function takesRegistrationsByRound(): bool
    {
        return $this->registrationManaged && $this->registrationByRound;
    }

    public function changeRegistrationWithoutAccount(bool $withoutAccount): void
    {
        $this->registrationWithoutAccount = $withoutAccount;
    }

    /**
     * Not before the event has a date: a guest's address is deleted 60 days after its last day (EraseParticipantEmails) -
     * without one it would stay forever
     */
    public function takesGuestRegistrations(): bool
    {
        return $this->registrationManaged && $this->registrationWithoutAccount && $this->endsAt() !== null;
    }

    public function changeRegistrationQuestions(RegistrationQuestions $questions): void
    {
        $this->registrationPrivacyText = $questions->privacyText;
        $this->registrationPrivacyTick = $questions->privacyTick;
        $this->registrationPhoneQuestion = $questions->phoneQuestion;
        $this->registrationAnswersUntil = $questions->answersUntil;
    }

    /** Moved with the dates of a copy (DuplicateCompetition) */
    public function changeRegistrationAnswersUntil(null|DateTimeImmutable $day): void
    {
        $this->registrationAnswersUntil = $day;
    }

    public function changeHasOwnRegistrationQuestions(bool $has): void
    {
        $this->registrationHasOwnQuestions = $has;
    }

    /**
     * Not before the event has a date: the answers are deleted 60 days after its last day (EraseParticipantEmails), as the
     * phone number
     */
    public function asksOwnRegistrationQuestions(): bool
    {
        return $this->registrationHasOwnQuestions && $this->endsAt() !== null;
    }

    /**
     * People can change their answers to the organiser's own questions to the end of the last day for it, else until the event's
     * first day - and never after the event
     */
    public function takesChangedRegistrationAnswers(DateTimeImmutable $now): bool
    {
        $zone = $this->registrationZone();
        $firstDay = $this->dateFrom ?? $this->dateTo;
        $closesAt = $this->registrationAnswersUntil !== null
            ? RegistrationAvailability::eventEndsAt($this->registrationAnswersUntil, null, $zone)
            : ($firstDay === null ? null : new DateTimeImmutable($firstDay->format('Y-m-d') . ' 00:00:00', new DateTimeZone($zone)));

        return $closesAt !== null && $now < $closesAt && $this->isOver($now) === false;
    }

    public function registrationQuestions(): RegistrationQuestions
    {
        return new RegistrationQuestions(
            $this->registrationPrivacyText,
            $this->registrationPrivacyTick,
            $this->registrationPhoneQuestion,
            hasEventDate: $this->dateFrom !== null || $this->dateTo !== null,
            answersUntil: $this->registrationAnswersUntil,
        );
    }

    /**
     * The registration window moves with the event's first day (EditCompetition `moveRoundsWithDate`): by the shift's
     * days, each moment keeping its wall-clock time in the registration's zone - the rule of a copy (DuplicateCompetition)
     */
    public function moveRegistrationWindowBy(DuplicateDateShift $shift): void
    {
        $this->registrationOpensAt = $shift->apply($this->registrationOpensAt, $this->registrationZone());
        $this->registrationClosesAt = $shift->apply($this->registrationClosesAt, $this->registrationZone());
        $this->registrationAnswersUntil = $shift->apply($this->registrationAnswersUntil);
    }

    public function changeCompetitorPageSettings(CompetitorPageSettings $settings): void
    {
        $this->competitorPages = $settings->competitorPages;
        $this->competitorPagesLiveResults = $settings->liveResultsBeforePublishing;
        $this->timeProposals = $settings->timeProposals;
        $this->qrTagMode = $settings->qrTagMode;
    }

    public function competitorPageSettings(): CompetitorPageSettings
    {
        return new CompetitorPageSettings(
            competitorPages: $this->competitorPages,
            liveResultsBeforePublishing: $this->competitorPagesLiveResults,
            timeProposals: $this->timeProposals,
            qrTagMode: $this->qrTagMode,
        );
    }

    public function changeParticipantClaimPolicy(null|ParticipantClaimPolicy $policy): void
    {
        $this->participantClaims = $policy;
    }

    /**
     * The join link of an online competition - also a new one in place of the old: the old one stops working at once.
     * The caller makes the token (OnlineToken::generate()).
     */
    public function assignOnlineJoinToken(string $token, DateTimeImmutable $at): void
    {
        $this->onlineJoinToken = $token;
        $this->onlineJoinTokenCreatedAt = $at;
    }

    /**
     * No join link (DisableOnlineJoin): the shared link stops working at once - switched on again, the event gets a new
     * one (there is no "off but kept" state, join-link.md §2)
     */
    public function removeOnlineJoinToken(): void
    {
        $this->onlineJoinToken = null;
        $this->onlineJoinTokenCreatedAt = null;
    }

    public function onlineDoor(): null|VenueDoorPolicy
    {
        return $this->onlineDoorSettings !== null ? VenueDoorPolicy::fromArray($this->onlineDoorSettings) : null;
    }

    /**
     * The event's own venue door - null = the venue's again
     */
    public function changeOnlineDoor(null|VenueDoorPolicy $door): void
    {
        $this->onlineDoorSettings = $door?->toArray();
    }

    public function loungeOpens(): LoungeOpens
    {
        return $this->onlineLoungeOpens ?? LoungeOpens::FirstStart;
    }

    public function changeLoungeOpens(null|LoungeOpens $opens): void
    {
        $this->onlineLoungeOpens = $opens;
    }

    public function changeParticipantNames(null|ParticipantNamesShown $shown, ParticipantNameOrder $order): void
    {
        $this->participantNames = $shown;
        $this->participantNameOrder = $order === ParticipantNameOrder::FirstLast ? null : $order;
    }

    public function participantNamesSetting(): ParticipantNamesSetting
    {
        return new ParticipantNamesSetting(
            $this->participantNames,
            $this->participantNameOrder ?? ParticipantNameOrder::FirstLast,
            $this->endsAt(),
        );
    }

    /**
     * The policy in effect (D3, R9): the organiser's choice, or automatic - `approval` while time proposals are effective
     * at an event that is not online by the series-aware rule (EventIsOnline::of(): an edition by its series' flag).
     */
    public function participantClaimPolicy(): ParticipantClaimPolicy
    {
        return ParticipantClaimPolicy::resolve(
            $this->participantClaims,
            $this->competitorPages,
            $this->timeProposals,
            EventIsOnline::of($this),
        );
    }

    /**
     * Whether a new registration can be made now - only for an event that manages registration and is publicly visible
     * (IsCompetitionPubliclyVisible, the caller asks it).
     */
    public function registrationAvailability(DateTimeImmutable $now, bool $publiclyVisible): RegistrationAvailability
    {
        if ($publiclyVisible === false) {
            return RegistrationAvailability::NotPublic;
        }

        return RegistrationAvailability::ofWindow($now, $this->registrationOpensAt, $this->registrationClosesAt, $this->endsAt());
    }

    /**
     * The zone of the registration window: the one saved with the settings, else the event's (or its series') country's.
     */
    public function registrationZone(): string
    {
        return RoundTimezone::resolve($this->registrationTimezone, $this->locationCountryCode, $this->series?->locationCountryCode);
    }

    /**
     * The end of the event's last day in its zone - registration without a closing time closes then, and nothing about
     * paying is sent after it. Null for an event without dates.
     */
    public function endsAt(): null|DateTimeImmutable
    {
        return RegistrationAvailability::eventEndsAt($this->dateFrom, $this->dateTo, $this->registrationZone());
    }

    public function isOver(DateTimeImmutable $now): bool
    {
        $endsAt = $this->endsAt();

        return $endsAt !== null && $now >= $endsAt;
    }

    /**
     * An edition's own visibility as a match candidate (IsCompetitionPubliclyVisible) - false for a one-time event,
     * which is never one
     */
    private function isEditionPubliclyVisible(): bool
    {
        return $this->series !== null && $this->isPubliclyVisible();
    }

    private function recordSeriesEditionsChangedUnless(bool $wasVisible): void
    {
        if ($wasVisible !== $this->isEditionPubliclyVisible()) {
            $this->recordSeriesEditionsChanged();
        }
    }

    private function recordSeriesEditionsChanged(): void
    {
        if ($this->series !== null) {
            $this->recordThat(new SeriesEditionsChanged($this->series->id));
        }
    }

    private static function normalizeCountryCode(null|string $countryCode): null|string
    {
        return $countryCode !== null ? strtolower($countryCode) : null;
    }
}
