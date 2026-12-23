<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\League\LeaguePlaceName;
use SpeedPuzzling\Web\Value\League\LeagueWizardCalendarWeek;
use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardSeason;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use SpeedPuzzling\Web\Value\RoundDay;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The league wizard's "Where and when do you play?" (LeagueWizardPlacesFormType): the places with their weekday and
 * time, the season (first night, how many weeks, the weeks without puzzling), how long a night's puzzle may take, the
 * divisions ("Do teams play in different groups?"), whether places compete against each other (each place then names the
 * side it plays for) and an awards night on a day of its own (a week after the last night unless another is picked).
 * Everything is checked here, before anything is written - the league's limits too (60 weeks, 400 nights).
 */
final class LeagueWizardPlacesFormData
{
    public const int MAX_PLACES = 6;
    public const int MAX_DIVISIONS = 6;

    #[Assert\NotBlank(message: 'league_wizard.country_required')]
    public null|string $country = null;

    #[Assert\NotNull(message: 'league_wizard.first_night_required')]
    public null|DateTimeImmutable $firstNight = null;

    #[Assert\NotNull(message: 'league_wizard.weeks_required')]
    #[Assert\Range(min: 1, max: League::MAX_WEEKS, notInRangeMessage: 'organizer_form.number_range')]
    public null|int $weeks = null;

    /**
     * Any day of each week without puzzling (Y-m-d) - what is not a day of the season is ignored (LeagueWizardSeason)
     *
     * @var list<null|string>
     */
    #[Assert\Count(max: League::MAX_WEEKS)]
    public array $skippedWeeks = [];

    #[Assert\NotNull(message: 'organizer_form.minutes_required')]
    #[Assert\Range(min: 1, max: 1440, notInRangeMessage: 'organizer_form.number_range')]
    public null|int $minutesLimit = null;

    /**
     * @var list<LeagueWizardPlaceFormData>
     */
    #[Assert\Valid]
    public array $places = [];

    public bool $hasDivisions = false;

    /**
     * @var list<null|string>
     */
    public array $divisions = [];

    public bool $sides = false;

    /**
     * "Each place has its own ranking" (side-tables.md): places that do not compete, each its own side of the league -
     * asked only while $sides is off, and nothing with one place alone
     */
    public bool $placesRankedApart = false;

    /**
     * "All groups share one results list": one round a night for every group instead of a round for each
     */
    public bool $groupsShareRound = false;

    public bool $awardsNight = false;

    public null|DateTimeImmutable $awardsDate = null;

    /**
     * @return list<LeagueWizardPlaceFormData>
     */
    public function filledPlaces(): array
    {
        return array_values(array_filter($this->places, static fn (LeagueWizardPlaceFormData $place): bool => $place->isFilled()));
    }

    /**
     * @return list<string>
     */
    public function divisionNames(): array
    {
        if ($this->hasDivisions === false) {
            return [];
        }

        return array_values(array_filter(array_map(static fn (null|string $name): string => trim((string) $name), $this->divisions), static fn (string $name): bool => $name !== ''));
    }

    /**
     * The side of each filled place, in their order - empty when places do not compete. Typed twice, the first spelling
     * wins ("Eastland" and "eastland" are one side); a place without one is '' (validate() asks for it).
     *
     * @return list<string>
     */
    public function sideOfPlaces(): array
    {
        if ($this->sides === false) {
            return [];
        }

        $spelling = [];

        return array_map(static function (LeagueWizardPlaceFormData $place) use (&$spelling): string {
            $side = trim((string) $place->side);

            return $spelling[mb_strtolower($side)] ??= $side;
        }, $this->filledPlaces());
    }

    /**
     * The sides that have a place, each once
     *
     * @return list<string>
     */
    public function sideNames(): array
    {
        return array_values(array_unique(array_filter($this->sideOfPlaces(), static fn (string $side): bool => $side !== '')));
    }

    /**
     * The venue of each filled place as its side, in their order (the first spelling) - empty unless every place has its
     * own ranking and there are at least two of them. One venue on two weekdays is one side.
     *
     * @return list<string>
     */
    public function rankedApart(): array
    {
        if ($this->sides || $this->placesRankedApart === false) {
            return [];
        }

        $venues = $this->venueOfPlaces();

        return count(array_unique($venues)) > 1 ? $venues : [];
    }

    /**
     * The places by name - one place on two days is one
     *
     * @return list<string>
     */
    public function venues(): array
    {
        return array_values(array_unique($this->venueOfPlaces()));
    }

    /**
     * @return list<string> the venue of each filled place, spelled as the first time
     */
    private function venueOfPlaces(): array
    {
        $spelling = [];

        return array_map(static function (LeagueWizardPlaceFormData $place) use (&$spelling): string {
            $venue = (string) LeaguePlaceName::normalize($place->name);

            return $spelling[LeaguePlaceName::key($venue)] ??= $venue;
        }, $this->filledPlaces());
    }

    public function groupsShareRound(): bool
    {
        return $this->groupsShareRound && $this->divisionNames() !== [];
    }

    /**
     * The groups typed under "Groups of players" that are sides already - the places say who plays for which side
     *
     * @return list<string>
     */
    public function groupsNamedAsSides(): array
    {
        $sides = array_map(mb_strtolower(...), $this->sideNames());

        return array_values(array_filter($this->divisionNames(), static fn (string $name): bool => in_array(mb_strtolower($name), $sides, true)));
    }

    /**
     * The season in weeks, the skipped ones among them - empty until the first night and the number of weeks are known
     *
     * @return list<LeagueWizardCalendarWeek>
     */
    public function calendar(): array
    {
        if ($this->firstNight === null || $this->weeks === null || $this->weeks < 1 || $this->weeks > League::MAX_WEEKS) {
            return [];
        }

        $skipped = [];

        foreach (array_slice($this->skippedWeeks, 0, League::MAX_WEEKS) as $day) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $day, $this->firstNight->getTimezone());

            if ($date !== false) {
                $skipped[] = $date;
            }
        }

        return LeagueWizardSeason::calendar($this->firstNight, $this->weeks, $skipped);
    }

    /**
     * The days picked for a place whose day changes, by the first day of their week - only weeks that are played, only
     * a day of that week (validate() says what else was typed); empty for a place with a weekday
     *
     * @return array<string, DateTimeImmutable> week's first day (Y-m-d) => the day
     */
    public function pickedDays(LeagueWizardPlaceFormData $place): array
    {
        if ($place->dayChanges() === false) {
            return [];
        }

        $picked = [];

        foreach ($this->calendar() as $calendarWeek) {
            $weekStart = $calendarWeek->startsOn->format('Y-m-d');
            $day = self::dayInWeek($calendarWeek->startsOn, $place->days[$weekStart] ?? null);

            if ($calendarWeek->week !== null && $day !== null) {
                $picked[$weekStart] = $day;
            }
        }

        return $picked;
    }

    /**
     * A typed day (Y-m-d) of the week starting on $weekStart - null when empty, unreadable or of another week
     */
    private static function dayInWeek(DateTimeImmutable $weekStart, null|string $typed): null|DateTimeImmutable
    {
        $typed = trim((string) $typed);
        $day = $typed === '' ? false : DateTimeImmutable::createFromFormat('!Y-m-d', $typed, $weekStart->getTimezone());

        if ($day === false || $day->format('Y-m-d') !== $typed) {
            return null;
        }

        $offset = (int) $weekStart->setTime(0, 0)->diff($day)->format('%r%a');

        return $offset >= 0 && $offset < RoundDay::DAYS_OF_WEEK ? $day : null;
    }

    /**
     * The first and the last day anybody plays (the weeks' first days while no weekday is picked; a place whose day
     * changes counts its weeks whole, whatever is picked) - null without a season
     *
     * @return null|array{first: DateTimeImmutable, last: DateTimeImmutable}
     */
    public function seasonDays(): null|array
    {
        $calendar = $this->calendar();

        if ($calendar === []) {
            return null;
        }

        // The calendar ends with a played week
        $first = $calendar[0]->startsOn;
        $last = $calendar[count($calendar) - 1]->startsOn;
        $weekdays = array_values(array_filter(array_map(static fn (LeagueWizardPlaceFormData $place): null|int => $place->fixedWeekday(), $this->filledPlaces()), static fn (null|int $weekday): bool => $weekday !== null));
        $changing = array_filter($this->filledPlaces(), static fn (LeagueWizardPlaceFormData $place): bool => $place->dayChanges()) !== [];
        $firstDays = array_map(static fn (int $weekday): DateTimeImmutable => LeagueWizardSeason::dayOf($first, $weekday), $weekdays);
        $lastDays = array_map(static fn (int $weekday): DateTimeImmutable => LeagueWizardSeason::dayOf($last, $weekday), $weekdays);

        // Its week whole: the first day of the first week, the last day of the last
        if ($changing) {
            $firstDays[] = $first;
            $lastDays[] = $last->modify(sprintf('+%d days', RoundDay::DAYS_OF_WEEK - 1));
        }

        return [
            'first' => $firstDays === [] ? $first : min($firstDays),
            'last' => $lastDays === [] ? $last : max($lastDays),
        ];
    }

    /**
     * The awards night unless another day is picked: a week after the last night
     */
    public function defaultAwardsDate(): null|DateTimeImmutable
    {
        return ($this->seasonDays()['last'] ?? null)?->modify('+7 days');
    }

    /**
     * The one awards night of every place - null without one
     */
    public function awardsOn(): null|DateTimeImmutable
    {
        return $this->awardsNight ? ($this->awardsDate?->setTime(0, 0) ?? $this->defaultAwardsDate()) : null;
    }

    /**
     * The place's time zone: the one picked, else the country's when it has only one - null = the organiser must pick
     */
    public function zoneOf(LeagueWizardPlaceFormData $place): null|string
    {
        $picked = trim((string) $place->timezone);

        if ($picked !== '' && LeagueWizardTimezones::isZone($picked)) {
            return $picked;
        }

        return LeagueWizardTimezones::onlyZoneOf($this->country);
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        $places = $this->filledPlaces();

        if ($this->places === []) {
            $context->buildViolation('league_wizard.places.place_required')->setTranslationDomain('messages')->atPath('places')->addViolation();
        }

        if (count($places) > self::MAX_PLACES) {
            $context->buildViolation('league_wizard.places.too_many_places')->setTranslationDomain('messages')->atPath('places')->addViolation();
        }

        $names = [];

        foreach ($this->places as $index => $place) {
            // An empty row more is no place - but the only one is asked for, and so is the name of one half filled in
            if ($place->isFilled() === false && $place->isStarted() === false && ($places !== [] || $index !== array_key_first($this->places))) {
                continue;
            }

            if ($place->isFilled() === false) {
                $context->buildViolation('league_wizard.places.place_name_required')->setTranslationDomain('messages')->atPath('places[' . $index . '].name')->addViolation();
            }

            if ($place->weekday === null) {
                $context->buildViolation('league_wizard.places.weekday_required')->setTranslationDomain('messages')->atPath('places[' . $index . '].weekday')->addViolation();
            }

            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim((string) $place->startTime)) !== 1) {
                $context->buildViolation('league_wizard.places.time_required')->setTranslationDomain('messages')->atPath('places[' . $index . '].startTime')->addViolation();
            }

            if ($this->zoneOf($place) === null) {
                $context->buildViolation('league_wizard.places.timezone_required')->setTranslationDomain('messages')->atPath('places[' . $index . '].timezone')->addViolation();
            }

            if ($place->isFilled() && LeaguePlaceName::isAllowed((string) $place->name) === false) {
                $context->buildViolation('league_wizard.places.place_characters')->setTranslationDomain('messages')->atPath('places[' . $index . '].name')->addViolation();
            }

            // Monday and Tuesday at one place are two rows; the same day twice is a mistake
            $key = LeaguePlaceName::key($place->name) . '|' . $place->weekday;

            if ($place->isFilled() && $place->weekday !== null && isset($names[$key])) {
                $context->buildViolation('league_wizard.places.place_twice')->setTranslationDomain('messages')->atPath('places[' . $index . '].weekday')->addViolation();
            }

            $names[$key] = true;

            // A day picked for a week of a place whose day changes is a day of that week
            if ($place->dayChanges()) {
                foreach ($this->calendar() as $calendarWeek) {
                    $typed = trim((string) ($place->days[$calendarWeek->startsOn->format('Y-m-d')] ?? ''));

                    if ($calendarWeek->week !== null && $typed !== '' && self::dayInWeek($calendarWeek->startsOn, $typed) === null) {
                        $context->buildViolation('league_wizard.places.day_outside_week')->setTranslationDomain('messages')
                            ->setParameter('%week%', (string) $calendarWeek->week)
                            ->atPath('places[' . $index . '].days')
                            ->addViolation();
                    }
                }
            }

            if ($this->sides && trim((string) $place->side) === '') {
                $context->buildViolation('league_wizard.places.side_required')->setTranslationDomain('messages')->atPath('places[' . $index . '].side')->addViolation();
            }
        }

        $divisions = $this->divisionNames();

        if ($this->hasDivisions && count($divisions) < 2) {
            $context->buildViolation('league_wizard.places.division_required')->setTranslationDomain('messages')->atPath('divisions')->addViolation();
        }

        if (count($divisions) > self::MAX_DIVISIONS) {
            $context->buildViolation('league_wizard.places.too_many_divisions')->setTranslationDomain('messages')->atPath('divisions')->addViolation();
        }

        foreach ($divisions as $division) {
            if (mb_strlen($division) > LeagueDivision::NAME_MAX_LENGTH) {
                $context->buildViolation('league_wizard.places.division_too_long')->setTranslationDomain('messages')->atPath('divisions')->addViolation();
            }
        }

        if (count(array_unique(array_map(mb_strtolower(...), $divisions))) !== count($divisions)) {
            $context->buildViolation('league_wizard.places.division_twice')->setTranslationDomain('messages')->atPath('divisions')->addViolation();
        }

        $sideNames = $this->sideNames();

        if (count($sideNames) === 1) {
            $context->buildViolation('league_wizard.places.sides_one')->setTranslationDomain('messages')->setParameter('%side%', $sideNames[0])->atPath('sides')->addViolation();
        }

        $groupsNamedAsSides = $this->groupsNamedAsSides();

        if ($groupsNamedAsSides !== []) {
            $context->buildViolation('league_wizard.places.groups_are_sides')->setTranslationDomain('messages')->setParameter('%names%', implode(', ', $groupsNamedAsSides))->atPath('divisions')->addViolation();
        }

        $seasonDays = $this->seasonDays();

        if ($this->awardsNight && $seasonDays !== null && $this->awardsOn() < $seasonDays['last']) {
            $context->buildViolation('league_wizard.places.awards_too_early')->setTranslationDomain('messages')->atPath('awardsDate')->addViolation();
        }

        // The awards night is a week of its own in the league
        if ($this->awardsNight && $this->weeks === League::MAX_WEEKS) {
            $context->buildViolation('league_wizard.places.too_many_weeks')->setTranslationDomain('messages')->setParameter('%max%', (string) (League::MAX_WEEKS - 1))->atPath('weeks')->addViolation();
        }

        $nights = ($this->weeks ?? 0) * count($places) * ($this->groupsShareRound() ? 1 : max(1, count($divisions)));

        if ($nights > League::MAX_WEEK_ROUNDS) {
            $context->buildViolation('league_wizard.places.too_many_nights')->setTranslationDomain('messages')
                ->setParameter('%count%', (string) $nights)
                ->setParameter('%max%', (string) League::MAX_WEEK_ROUNDS)
                ->atPath('weeks')
                ->addViolation();
        }
    }
}
