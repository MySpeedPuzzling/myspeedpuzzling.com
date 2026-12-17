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
     * The first and the last day anybody plays (the weeks' first days while no weekday is picked) - null without a season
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
        $weekdays = array_values(array_filter(array_map(static fn (LeagueWizardPlaceFormData $place): null|int => $place->weekday, $this->filledPlaces()), static fn (null|int $weekday): bool => $weekday !== null && $weekday >= 1 && $weekday <= 7));

        return [
            'first' => $weekdays === [] ? $first : min(array_map(static fn (int $weekday): DateTimeImmutable => LeagueWizardSeason::dayOf($first, $weekday), $weekdays)),
            'last' => $weekdays === [] ? $last : max(array_map(static fn (int $weekday): DateTimeImmutable => LeagueWizardSeason::dayOf($last, $weekday), $weekdays)),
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

        $nights = ($this->weeks ?? 0) * count($places) * max(1, count($divisions));

        if ($nights > League::MAX_WEEK_ROUNDS) {
            $context->buildViolation('league_wizard.places.too_many_nights')->setTranslationDomain('messages')
                ->setParameter('%count%', (string) $nights)
                ->setParameter('%max%', (string) League::MAX_WEEK_ROUNDS)
                ->atPath('weeks')
                ->addViolation();
        }
    }
}
