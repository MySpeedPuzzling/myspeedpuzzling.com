<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\League\LeaguePlaceName;
use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The league wizard's "Where and when do you play?" (LeagueWizardPlacesFormType): the places with their weekday and
 * time, the season (first night, how many weeks), how long a night's puzzle may take, the divisions ("Do teams play in
 * different groups?"), whether places compete against each other (sides) and an awards night after the last week.
 * Everything is checked here, before anything is written - the league's limits too (60 weeks, 400 nights).
 */
final class LeagueWizardPlacesFormData
{
    public const int MAX_PLACES = 6;
    public const int MAX_DIVISIONS = 6;

    #[Assert\NotBlank]
    public null|string $country = null;

    #[Assert\NotNull]
    public null|DateTimeImmutable $firstNight = null;

    #[Assert\NotNull]
    #[Assert\Range(min: 1, max: League::MAX_WEEKS)]
    public null|int $weeks = null;

    #[Assert\NotNull]
    #[Assert\Range(min: 1, max: 1440)]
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
     * The side of each filled place, in their order - empty when places do not compete
     *
     * @return list<string>
     */
    public function sideOfPlaces(): array
    {
        if ($this->sides === false) {
            return [];
        }

        return array_map(
            static fn (LeagueWizardPlaceFormData $place): string => trim((string) $place->side) !== '' ? trim((string) $place->side) : trim((string) $place->name),
            $this->filledPlaces(),
        );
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

        if ($places === []) {
            $context->buildViolation('league_wizard.places.place_required')->setTranslationDomain('messages')->atPath('places')->addViolation();

            return;
        }

        if (count($places) > self::MAX_PLACES) {
            $context->buildViolation('league_wizard.places.too_many_places')->setTranslationDomain('messages')->atPath('places')->addViolation();
        }

        $names = [];

        foreach ($this->places as $index => $place) {
            if ($place->isFilled() === false) {
                continue;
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

            if (LeaguePlaceName::isAllowed((string) $place->name) === false) {
                $context->buildViolation('league_wizard.places.place_characters')->setTranslationDomain('messages')->atPath('places[' . $index . '].name')->addViolation();
            }

            $key = LeaguePlaceName::key($place->name);

            if (isset($names[$key])) {
                $context->buildViolation('league_wizard.places.place_twice')->setTranslationDomain('messages')->atPath('places[' . $index . '].name')->addViolation();
            }

            $names[$key] = true;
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

        if ($this->sides && count(array_unique(array_map(mb_strtolower(...), $this->sideOfPlaces()))) < 2) {
            $context->buildViolation('league_wizard.places.sides_two')->setTranslationDomain('messages')->atPath('sides')->addViolation();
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
