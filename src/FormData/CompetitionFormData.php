<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Value\EventType;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[Assert\Callback('validateOfflineFields')]
#[Assert\Callback('validateDates')]
final class CompetitionFormData
{
    // The days an event may last beyond those its rounds span ($roundsSpanDays): a season typed before its rounds exist
    // fits, a placeholder year or a wrong year does not
    private const int MAX_DURATION_DAYS = 92;

    public function __construct(
        #[Assert\NotBlank(message: 'organizer_form.name_required')]
        #[Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')]
        public null|string $name = null,
        #[Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')]
        public null|string $shortcut = null,
        public null|string $description = null,
        #[Assert\Url(message: 'organizer_form.link_invalid')]
        #[Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')]
        public null|string $link = null,
        #[Assert\Url(message: 'organizer_form.link_invalid')]
        #[Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')]
        public null|string $registrationLink = null,
        #[Assert\Url(message: 'organizer_form.link_invalid')]
        #[Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')]
        public null|string $resultsLink = null,
        #[Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')]
        public null|string $location = null,
        public null|string $locationCountryCode = null,
        public null|DateTimeImmutable $dateFrom = null,
        public null|DateTimeImmutable $dateTo = null,
        #[Assert\NotNull(message: 'organizer_form.online_required')]
        public null|bool $isOnline = null,
        public bool $isRecurring = false,
        public null|UploadedFile $logo = null,
        /** @var array<string> */
        public array $maintainers = [],
        // The "URL" field of the edit forms (CompetitionFormType `url_field`), checked by CompetitionUrlField
        public null|string $slug = null,
        // docs/features/organizations/README.md - the "Organization" select (one-time events and series only)
        public null|string $organizationId = null,
        // "Who can enter"
        #[Assert\Length(max: 120, maxMessage: 'organizer_form.too_long')]
        public null|string $eligibility = null,
        // What kind of event - none = not set (EventTypesType)
        /** @var list<EventType> */
        public array $eventTypes = [],
        // "When it happens" (series only)
        #[Assert\Length(max: 160, maxMessage: 'organizer_form.too_long')]
        public null|string $schedule = null,
        // "Move the rounds too" (edit form, `move_rounds_field`) - ticked by default where it is offered
        public bool $moveRoundsWithDate = false,
        // "Use the series' logo instead" (edit forms, `remove_logo_field`): the own logo goes, the inherited one shows
        // (EventLogo) - a new logo chosen in the same save wins
        public bool $removeLogo = false,
        // The days between its first and its last round (EventRoundsSpan) - 0 for an event without rounds
        public int $roundsSpanDays = 0,
    ) {
    }

    public function validateOfflineFields(ExecutionContextInterface $context): void
    {
        if ($this->isOnline !== false) {
            return;
        }

        // A series has no place of its own: every edition has its own location, dates, rounds, participants and
        // results - the series' location is optional, filled in only when it always takes place at the same venue
        if ($this->isRecurring) {
            return;
        }

        if ($this->location === null || trim($this->location) === '') {
            $context->buildViolation('organizer_form.place_required')
                ->atPath('location')
                ->addViolation();
        }

        if ($this->dateFrom === null) {
            $context->buildViolation('organizer_form.first_day_required')
                ->atPath('dateFrom')
                ->addViolation();
        }

        if ($this->dateTo === null) {
            $context->buildViolation('organizer_form.last_day_required')
                ->atPath('dateTo')
                ->addViolation();
        }
    }

    public function validateDates(ExecutionContextInterface $context): void
    {
        if ($this->dateFrom === null || $this->dateTo === null) {
            return;
        }

        if ($this->dateTo < $this->dateFrom) {
            $context->buildViolation('competition_date_to_before_date_from')
                ->atPath('dateTo')
                ->addViolation();

            return;
        }

        // Placeholder ranges like 1.1.–31.12. ("sometime this year") must not
        // enter the system — they would show as a live event the entire year.
        // Rounds that span months (a league's event, or a copy of one) are no placeholder: they make it as long as they
        // are. Lengths are compared, not days - the rounds may move with the dates in the same save
        $limit = $this->roundsSpanDays + self::MAX_DURATION_DAYS;

        if ($this->dateFrom->diff($this->dateTo)->days > $limit) {
            $context->buildViolation('competition_duration_too_long', ['%limit%' => $limit])
                ->atPath('dateTo')
                ->addViolation();
        }
    }

    /**
     * @param int $roundsSpanDays EventRoundsSpan::daysOf() the event
     */
    public static function fromCompetition(Competition $competition, int $roundsSpanDays): self
    {
        $data = new self();
        $data->roundsSpanDays = $roundsSpanDays;
        $data->name = $competition->name;
        $data->shortcut = $competition->shortcut;
        $data->description = $competition->description;
        $data->link = $competition->link;
        $data->registrationLink = $competition->registrationLink;
        $data->resultsLink = $competition->resultsLink;
        $data->location = $competition->location;
        $data->locationCountryCode = $competition->locationCountryCode;
        $data->dateFrom = $competition->dateFrom;
        $data->dateTo = $competition->dateTo;
        $data->isOnline = $competition->isOnline;
        $data->eligibility = $competition->eligibility;
        // An edition without its own shows its series' - saved unchanged it keeps following them
        $data->eventTypes = $competition->eventTypes()->types ?? [];
        $data->organizationId = $competition->organization?->id->toString();

        $maintainerIds = [];
        foreach ($competition->maintainers as $maintainer) {
            $maintainerIds[] = $maintainer->id->toString();
        }
        $data->maintainers = $maintainerIds;

        return $data;
    }
}
