<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Results\League\LeagueLink;
use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;
use SpeedPuzzling\Web\Value\RegistrationDivisionQuestion;
use SpeedPuzzling\Web\Value\RegistrationPhoneQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestions;

/**
 * @phpstan-type CompetitionEventDatabaseRow array{
 *     id: string,
 *     name: string,
 *     shortcut: null|string,
 *     location: null|string,
 *     location_country_code: null|string,
 *     date_from: null|string,
 *     date_to: null|string,
 *     logo: null|string,
 *     description: null|string,
 *     link: null|string,
 *     registration_link: null|string,
 *     results_link: null|string,
 *     slug: null|string,
 *     tag_id: null|string,
 *     is_online: bool|string,
 *     series_id: null|string,
 *     added_by_player_id: null|string,
 *     approved_at: null|string,
 *     rejected_at: null|string,
 *     rejection_reason: null|string,
 *     created_at: null|string,
 *     event_status?: null|string,
 *     sort_date?: null|string,
 *     added_by_player_name?: null|string,
 *     registration_managed?: bool|string,
 *     registration_by_round?: bool|string,
 *     registration_division_question?: null|string,
 *     registration_without_account?: null|bool|string,
 *     participant_names?: null|string,
 *     registration_privacy_text?: null|string,
 *     registration_privacy_tick?: null|bool|string,
 *     registration_phone_question?: null|string,
 *     registration_answers_until?: null|string,
 *     registration_has_own_questions?: null|bool|string,
 *     capacity?: null|int|string,
 *     registration_opens_at?: null|string,
 *     registration_closes_at?: null|string,
 *     entry_fee_text?: null|string,
 *     payment_instructions?: null|string,
 *     registration_timezone?: null|string,
 *     has_page_sections?: bool|string,
 *     has_published_official_results?: bool|string,
 *     published_standings?: null|string,
 *     bracket_round_ids?: null|string,
 *     competitor_pages?: bool|string,
 *     public_leagues?: null|string,
 *     organization_id?: null|string,
 *     is_draft?: bool|string,
 *     eligibility?: null|string,
 *     event_types?: null|string,
 *     organization_ref_id?: null|string,
 *     organization_ref_name?: null|string,
 *     organization_ref_short_name?: null|string,
 *     organization_ref_slug?: null|string,
 *     organization_ref_logo?: null|string,
 *     effective_logo?: null|string,
 *     effective_logo_source?: null|string,
 *     organization_ref_public?: bool|string,
 *     has_photos?: bool|string,
 *     has_event_collection?: bool|string,
 *     has_giveaways?: bool|string,
 * }
 */
readonly final class CompetitionEvent
{
    public null|string $link;
    public null|string $registrationLink;
    public null|string $resultsLink;

    /**
     * @param list<PublishedStandingRef> $publishedStandings
     * @param list<string> $bracketRoundIds
     * @param list<LeagueLink> $leagues
     */
    public function __construct(
        public string $id,
        public string $name,
        public null|string $shortcut,
        public null|string $logo,
        public null|string $description,
        null|string $link,
        null|string $registrationLink,
        null|string $resultsLink,
        public null|string $location,
        public null|CountryCode $locationCountryCode,
        public null|DateTimeImmutable $dateFrom,
        public null|DateTimeImmutable $dateTo,
        public null|string $slug,
        public null|string $tagId,
        public bool $isOnline,
        public null|string $seriesId,
        public null|string $addedByPlayerId,
        public null|DateTimeImmutable $approvedAt,
        public null|DateTimeImmutable $rejectedAt,
        public null|string $rejectionReason,
        public null|DateTimeImmutable $createdAt,
        public null|string $eventStatus = null,
        public null|string $addedByPlayerName = null,
        public bool $registrationManaged = false,
        public null|int $capacity = null,
        public null|DateTimeImmutable $registrationOpensAt = null,
        public null|DateTimeImmutable $registrationClosesAt = null,
        public null|string $entryFeeText = null,
        public null|string $paymentInstructions = null,
        public null|string $registrationTimezone = null,
        // "People choose their rounds" - only while registration is managed (registration.md "Per round")
        public bool $registrationByRound = false,
        public RegistrationDivisionQuestion $registrationDivisionQuestion = RegistrationDivisionQuestion::Off,
        // "Allow registration without an account" - only while registration is managed
        public bool $registrationWithoutAccount = false,
        // What the registration asks and says (registration.md "Who gets my data?") - as saved
        public RegistrationQuestions $registrationQuestions = new RegistrationQuestions(),
        // The organiser wrote questions of their own (GetRegistrationQuestions) - only while registration is managed
        public bool $registrationHasOwnQuestions = false,
        // How the event's public pages show names - null = in full
        public null|ParticipantNamesShown $participantNames = null,
        // An organiser-written section shows on the page (GetCompetitionPageSections) - only GetCompetitionEvents::byId()
        // reads it, so the event and edition pages query sections only when there is one to show
        public bool $hasPageSections = false,
        // A round shows published official results (GetPublishedRoundResults::sqlShowsOfficialResults()) - only
        // GetCompetitionEvents::byId() reads it, so the result counts look at official results only when there are some
        public bool $hasPublishedOfficialResults = false,
        // A one-time event's own organization (docs/features/organizations/README.md) - only GetCompetitionEvents::byId()
        // reads it; an edition's is its series' (CompetitionSeriesOverview::$organization)
        public null|OrganizationRef $organization = null,
        // "Who can enter" - its own (an edition without one shows its series')
        public null|string $eligibility = null,
        public bool $isDraft = false,
        // What kind of event - its own (an edition without them shows its series'), null = not set
        public null|EventTypes $eventTypes = null,
        // Its published standings (competition toolkit A7), by position - only GetCompetitionEvents::byId() reads them, in
        // its own statement: the event, edition and round pages link them at no statement of their own
        public array $publishedStandings = [],
        // The rounds of its declared advancement steps (competition toolkit A9), lower case - only GetCompetitionEvents::byId()
        // reads them, in its own statement: the event, edition and round pages link the bracket at no statement of their own
        public array $bracketRoundIds = [],
        // Public competitor pages are on (competition toolkit B1) - the event and edition pages link its competitor list
        public bool $competitorPages = false,
        // The public leagues holding a round of it (leagues PUB) - only GetCompetitionEvents::byId() reads them, in its
        // own statement: the event and edition pages link them at no statement of their own
        public array $leagues = [],
        // Something to show on its Photos page (docs/features/galleries.md §5.1, E1: a shared finish photo) - only
        // GetCompetitionEvents::byId(withPhotos: true) reads it, so only the event and edition pages pay for it
        public bool $hasPhotos = false,
        // A collection of puzzles people bring is turned on for it or for its series
        // (docs/features/collections/event-collections.md) - only GetCompetitionEvents::byId(withPhotos: true) reads it, so a
        // page without one runs no statement about it
        public bool $hasEventCollection = false,
        // A giveaway that drew and is not removed (docs/features/online-competitions/venue-parts.md §6) - only then do the
        // event page and the round's results page read the giveaways (GetPublicOnlineGiveaways)
        public bool $hasGiveaways = false,
        // The logo it shows (EventLogo: its own, else its series', else its publicly visible organization's) - only
        // GetCompetitionEvents::byId() and search() read it; null there = none at all
        public null|EventLogo $effectiveLogo = null,
    ) {
        $this->link = $this->appendUtm($link);
        // While the event manages registration on MySpeedPuzzling the external link stays saved but is not shown -
        // one way to register (docs/features/competitions-management/registration.md)
        $this->registrationLink = $registrationManaged ? null : $this->appendUtm($registrationLink);
        $this->resultsLink = $this->appendUtm($resultsLink);
    }

    /**
     * @param CompetitionEventDatabaseRow $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $isOnline = $row['is_online'];
        if (is_string($isOnline)) {
            $isOnline = $isOnline === 't' || $isOnline === '1' || $isOnline === 'true';
        }

        return new self(
            id: $row['id'],
            name: $row['name'],
            shortcut: $row['shortcut'],
            logo: $row['logo'],
            description: $row['description'],
            link: $row['link'],
            registrationLink: $row['registration_link'],
            resultsLink: $row['results_link'],
            location: $row['location'],
            locationCountryCode: $row['location_country_code'] !== null ? CountryCode::fromCode($row['location_country_code']) : null,
            dateFrom: $row['date_from'] !== null ? new DateTimeImmutable($row['date_from'])->setTime(9, 0) : null,
            dateTo: $row['date_to'] !== null ? new DateTimeImmutable($row['date_to']) : null,
            slug: $row['slug'],
            tagId: $row['tag_id'],
            isOnline: $isOnline,
            seriesId: $row['series_id'],
            addedByPlayerId: $row['added_by_player_id'],
            approvedAt: $row['approved_at'] !== null ? new DateTimeImmutable($row['approved_at']) : null,
            rejectedAt: $row['rejected_at'] !== null ? new DateTimeImmutable($row['rejected_at']) : null,
            rejectionReason: $row['rejection_reason'],
            createdAt: $row['created_at'] !== null ? new DateTimeImmutable($row['created_at']) : null,
            eventStatus: $row['event_status'] ?? null,
            addedByPlayerName: $row['added_by_player_name'] ?? null,
            registrationManaged: self::parseBool($row['registration_managed'] ?? false),
            capacity: isset($row['capacity']) ? (int) $row['capacity'] : null,
            registrationOpensAt: isset($row['registration_opens_at']) ? new DateTimeImmutable($row['registration_opens_at']) : null,
            registrationClosesAt: isset($row['registration_closes_at']) ? new DateTimeImmutable($row['registration_closes_at']) : null,
            entryFeeText: $row['entry_fee_text'] ?? null,
            paymentInstructions: $row['payment_instructions'] ?? null,
            registrationTimezone: $row['registration_timezone'] ?? null,
            registrationByRound: self::parseBool($row['registration_managed'] ?? false) && self::parseBool($row['registration_by_round'] ?? false),
            registrationDivisionQuestion: RegistrationDivisionQuestion::tryFrom((string) ($row['registration_division_question'] ?? '')) ?? RegistrationDivisionQuestion::Off,
            registrationWithoutAccount: self::parseBool($row['registration_managed'] ?? false) && self::parseBool($row['registration_without_account'] ?? false),
            registrationQuestions: new RegistrationQuestions(
                $row['registration_privacy_text'] ?? null,
                self::parseBool($row['registration_privacy_tick'] ?? false),
                RegistrationPhoneQuestion::tryFrom($row['registration_phone_question'] ?? '') ?? RegistrationPhoneQuestion::Off,
                hasEventDate: $row['date_from'] !== null || $row['date_to'] !== null,
                answersUntil: isset($row['registration_answers_until']) ? new DateTimeImmutable($row['registration_answers_until']) : null,
            ),
            registrationHasOwnQuestions: self::parseBool($row['registration_managed'] ?? false) && self::parseBool($row['registration_has_own_questions'] ?? false),
            participantNames: ParticipantNamesShown::tryFrom($row['participant_names'] ?? ''),
            hasPageSections: self::parseBool($row['has_page_sections'] ?? false),
            hasPublishedOfficialResults: self::parseBool($row['has_published_official_results'] ?? false),
            organization: OrganizationRef::fromRow($row, 'organization_ref_'),
            eligibility: $row['eligibility'] ?? null,
            isDraft: self::parseBool($row['is_draft'] ?? false),
            eventTypes: EventTypes::fromJson($row['event_types'] ?? null),
            publishedStandings: PublishedStandingRef::listFromJson($row['published_standings'] ?? null),
            bracketRoundIds: self::bracketRoundIds($row['bracket_round_ids'] ?? null),
            competitorPages: self::parseBool($row['competitor_pages'] ?? false),
            leagues: LeagueLink::listFromJson($row['public_leagues'] ?? null),
            hasPhotos: self::parseBool($row['has_photos'] ?? false),
            hasEventCollection: self::parseBool($row['has_event_collection'] ?? false),
            hasGiveaways: self::parseBool($row['has_giveaways'] ?? false),
            effectiveLogo: EventLogo::fromRow($row['effective_logo'] ?? null, $row['effective_logo_source'] ?? null),
        );
    }

    /** Competition::asksOwnRegistrationQuestions(): without a day there would be none to count the deleting from */
    public function asksOwnRegistrationQuestions(): bool
    {
        return $this->registrationHasOwnQuestions && ($this->dateFrom !== null || $this->dateTo !== null);
    }

    /**
     * Whether the event only starts on a later calendar day than the given one — i.e. it is still
     * "upcoming" on that day. The start is COALESCE(date_from, date_to), the same rule the event lists
     * classify by; an undated event is perpetual and never upcoming. Compared by calendar day on purpose:
     * `fromDatabaseRow` pins dateFrom to 09:00, so datetimes would disagree with the SQL `::date` rule.
     */
    public function startsAfter(DateTimeImmutable $day): bool
    {
        $start = $this->dateFrom ?? $this->dateTo;

        if ($start === null) {
            return false;
        }

        return $start->format('Y-m-d') > $day->format('Y-m-d');
    }

    /**
     * The day of a one-day event - its round form asks only for the time. Null when the event spans days or is undated.
     */
    public function singleDay(): null|DateTimeImmutable
    {
        if ($this->dateFrom === null || $this->dateTo === null) {
            return null;
        }

        return $this->dateFrom->format('Y-m-d') === $this->dateTo->format('Y-m-d') ? $this->dateFrom : null;
    }

    /**
     * The event has declared advancement steps (competition toolkit A9) - its bracket page exists.
     */
    public function hasBracket(): bool
    {
        return $this->bracketRoundIds !== [];
    }

    /**
     * The round takes part in a declared advancement step - its results page links the bracket.
     */
    public function bracketIncludesRound(string $roundId): bool
    {
        return in_array(strtolower($roundId), $this->bracketRoundIds, true);
    }

    /**
     * @return list<string>
     */
    private static function bracketRoundIds(null|string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        $ids = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }

    private static function parseBool(bool|string $value): bool
    {
        if (is_string($value)) {
            return $value === 't' || $value === '1' || $value === 'true';
        }

        return $value;
    }

    private function appendUtm(null|string $link): null|string
    {
        if ($link === null) {
            return null;
        }

        return $link . (str_contains($link, '?') ? '&' : '?') . 'utm_source=myspeedpuzzling';
    }
}
