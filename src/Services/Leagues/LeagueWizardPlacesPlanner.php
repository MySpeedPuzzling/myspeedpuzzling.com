<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Exceptions\LeagueWizardNightTimeRefused;
use SpeedPuzzling\Web\FormData\LeagueWizardPlaceFormData;
use SpeedPuzzling\Web\FormData\LeagueWizardPlacesFormData;
use SpeedPuzzling\Web\Message\AddCompetition;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddEdition;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPlaces;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Value\EventType;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\League\LeaguePlaceName;
use SpeedPuzzling\Web\Value\League\LeagueWizardNight;
use SpeedPuzzling\Web\Value\League\LeagueWizardPlacesPlan;
use SpeedPuzzling\Web\Value\League\LeagueWizardWeekPlan;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the league wizard's "Where and when do you play?" creates (creation-wizard.md "A league", J5/J16), planned
 * before anything is written - shown as a preview first, then sent as one SetUpLeagueWizardPlaces:
 *
 * - **Places that compete against each other (sides, J16)**: ONE event holding every place's nights, a night per week
 *   per place per group named by its place ("Week 3 - Harbour Hall - Competitive").
 * - **Otherwise (J5)**: one event per place holding all its nights ("Week 3 - Competitive").
 *
 * The event is an edition of a series home, a one-time event of an organization home (at the place, or the places).
 * Each night starts at its place's local time in the place's own zone (LeagueWizardSeason); an awards night only moves
 * the events' last day a week on. Weeks are matched across places by date.
 */
readonly final class LeagueWizardPlacesPlanner
{
    private const int LOCATION_MAX_LENGTH = 255;

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws LeagueWizardNightTimeRefused
     */
    public function plan(LeagueWizardState $state, LeagueWizardPlacesFormData $data, string $playerId, bool $notifyAdmin): LeagueWizardPlacesPlan
    {
        assert($data->firstNight !== null && $data->weeks !== null && $data->minutesLimit !== null && $data->country !== null);

        $places = $data->filledPlaces();
        $divisions = $data->divisionNames();
        $sides = $data->sideOfPlaces();
        $oneEvent = $sides !== [] && count($places) > 1;
        $zones = array_map(static function (LeagueWizardPlaceFormData $place) use ($data): string {
            $zone = $data->zoneOf($place);
            assert($zone !== null);

            return $zone;
        }, $places);

        $nights = LeagueWizardSeason::nights(
            $data->firstNight,
            $data->weeks,
            array_map(static fn (LeagueWizardPlaceFormData $place, string $zone): array => [
                'weekday' => (int) $place->weekday,
                'startTime' => trim((string) $place->startTime),
                'timezone' => $zone,
            ], $places, $zones),
        );

        $lastWeek = $data->weeks + ($data->awardsNight ? 1 : 0);
        $placeNames = array_map(static fn (LeagueWizardPlaceFormData $place): string => (string) LeaguePlaceName::normalize($place->name), $places);

        /** @var list<array{id: UuidInterface, name: string, location: string, places: list<int>}> $events */
        $events = [];

        if ($oneEvent) {
            $events[] = ['id' => Uuid::uuid7(), 'name' => $state->name, 'location' => self::location($placeNames), 'places' => array_keys($places)];
        } else {
            foreach ($places as $index => $place) {
                $events[] = [
                    'id' => Uuid::uuid7(),
                    'name' => count($places) > 1 ? sprintf('%s - %s', $state->name, $placeNames[$index]) : $state->name,
                    'location' => $placeNames[$index],
                    'places' => [$index],
                ];
            }
        }

        $eventOfPlace = [];
        $eventMessages = [];
        $preview = [];

        foreach ($events as $event) {
            $first = null;
            $last = null;
            $previewPlaces = [];

            foreach ($event['places'] as $placeIndex) {
                $eventOfPlace[$placeIndex] = $event['id'];
                $placeFirst = LeagueWizardSeason::dayOf($data->firstNight, 1, (int) $places[$placeIndex]->weekday);
                $first = $first === null ? $placeFirst : min($first, $placeFirst);
                $last = max($last ?? $placeFirst, LeagueWizardSeason::dayOf($data->firstNight, $lastWeek, (int) $places[$placeIndex]->weekday));
                $placeNights = array_values(array_filter($nights, static fn (LeagueWizardNight $night): bool => $night->place === $placeIndex));

                $previewPlaces[] = [
                    'name' => $placeNames[$placeIndex],
                    'side' => $sides[$placeIndex] ?? null,
                    'timezone' => $zones[$placeIndex],
                    'first' => RoundTimezone::toLocal($placeNights[0]->startsAt, $zones[$placeIndex]),
                    'last' => RoundTimezone::toLocal($placeNights[count($placeNights) - 1]->startsAt, $zones[$placeIndex]),
                    'nights' => count($placeNights),
                ];
            }

            assert($first !== null);
            $eventMessages[] = $this->event($state, $event['id'], $event['name'], $event['location'], $data->country, $first, $last, $playerId, $notifyAdmin);
            $preview[] = ['name' => $event['name'], 'places' => $previewPlaces, 'nights' => count($event['places']) * $data->weeks * max(1, count($divisions))];
        }

        $rounds = [];
        $weeks = [];

        foreach ($nights as $night) {
            $weekRounds = [];

            foreach ($divisions === [] ? [null] : $divisions as $division) {
                $roundId = Uuid::uuid7();
                $rounds[] = new AddCompetitionRound(
                    roundId: $roundId,
                    competitionId: $eventOfPlace[$night->place]->toString(),
                    name: $this->roundName($night->week, $oneEvent ? $placeNames[$night->place] : null, $division),
                    minutesLimit: $data->minutesLimit,
                    startsAt: $night->startsAt,
                    timezone: $zones[$night->place],
                    badgeBackgroundColor: null,
                    badgeTextColor: null,
                    category: $state->category,
                );
                // Every night knows its place and the place's side: ROSTER enters a team only into its own place's nights
                $weekRounds[] = ['roundId' => $roundId->toString(), 'division' => $division, 'place' => mb_substr($placeNames[$night->place], 0, LeagueWeekRound::PLACE_MAX_LENGTH), 'side' => $sides[$night->place] ?? null];
            }

            $weeks[$night->week] = [...($weeks[$night->week] ?? []), ...$weekRounds];
        }

        $weekPlans = [];

        foreach ($weeks as $week => $weekRounds) {
            $weekPlans[] = new LeagueWizardWeekPlan(LeagueWizardSeason::weekStart($data->firstNight, $week), $weekRounds);
        }

        return new LeagueWizardPlacesPlan(
            message: new SetUpLeagueWizardPlaces(
                leagueId: $state->leagueId,
                actingPlayerId: $playerId,
                events: $eventMessages,
                rounds: $rounds,
                divisions: $divisions,
                sides: array_values(array_unique($sides)),
                weeks: $weekPlans,
            ),
            events: $preview,
            awardsNight: $data->awardsNight ? LeagueWizardSeason::weekStart($data->firstNight, $data->weeks + 1) : null,
        );
    }

    private function roundName(int $week, null|string $place, null|string $division): string
    {
        return match (true) {
            $place !== null && $division !== null => $this->translator->trans('league_wizard.places.round_name_place_division', ['%week%' => $week, '%place%' => $place, '%division%' => $division]),
            $place !== null => $this->translator->trans('league_wizard.places.round_name_place', ['%week%' => $week, '%place%' => $place]),
            $division !== null => $this->translator->trans('league_wizard.places.round_name_division', ['%week%' => $week, '%division%' => $division]),
            default => $this->translator->trans('league_wizard.places.round_name', ['%week%' => $week]),
        };
    }

    /**
     * @param list<string> $places
     */
    private static function location(array $places): string
    {
        return mb_substr(implode(', ', $places), 0, self::LOCATION_MAX_LENGTH);
    }

    private function event(LeagueWizardState $state, UuidInterface $id, string $name, string $location, string $country, DateTimeImmutable $first, DateTimeImmutable $last, string $playerId, bool $notifyAdmin): AddCompetition|AddEdition
    {
        if ($state->seriesId !== null) {
            return new AddEdition(
                competitionId: $id,
                seriesId: $state->seriesId,
                name: $name,
                dateFrom: $first,
                dateTo: $last,
                registrationLink: null,
                resultsLink: null,
                isDraft: true,
            );
        }

        return new AddCompetition(
            competitionId: $id,
            playerId: $playerId,
            name: $name,
            shortcut: null,
            description: null,
            link: null,
            registrationLink: null,
            resultsLink: null,
            location: $location,
            locationCountryCode: $country,
            dateFrom: $first,
            dateTo: $last,
            isOnline: false,
            logo: null,
            maintainerIds: [],
            notifyAdmin: $notifyAdmin,
            organizationId: $state->organizationId,
            eventTypes: EventTypes::of([EventType::Competition]),
            isDraft: true,
        );
    }
}
