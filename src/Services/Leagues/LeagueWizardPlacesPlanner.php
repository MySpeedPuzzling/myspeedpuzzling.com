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
use SpeedPuzzling\Web\Message\SetCompetitionDivisions;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPlaces;
use SpeedPuzzling\Web\Value\DivisionInput;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Value\EventType;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\League\LeaguePlaceName;
use SpeedPuzzling\Web\Value\League\LeagueWizardCalendarWeek;
use SpeedPuzzling\Web\Value\League\LeagueWizardNight;
use SpeedPuzzling\Web\Value\League\LeagueWizardPlacesPlan;
use SpeedPuzzling\Web\Value\League\LeagueWizardWeekPlan;
use SpeedPuzzling\Web\Value\RoundDay;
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
 * A place listed for several weekdays is one event (or one part of the shared one) with a place per weekday - "Harbour
 * Hall (Monday)", "Harbour Hall (Tuesday)" - so nights, sides and the roster import keep them apart.
 *
 * Two optional answers (side-tables.md): **each place has its own ranking** - places that do not compete are each a side
 * of the league whose tables are ranked on their own; **all groups play in one round** - one round a night, its event has
 * the groups as divisions, and a result's division says which group it counts for.
 *
 * The event is an edition of a series home, a one-time event of an organization home (at the place, or the places).
 * Each night starts at its place's local time in the place's own zone, in the weeks that are played
 * (LeagueWizardSeason). The awards night is the events' last day and a last week of the league that never counts.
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
        $zones = array_map(static function (LeagueWizardPlaceFormData $place) use ($data): string {
            $zone = $data->zoneOf($place);
            assert($zone !== null);

            return $zone;
        }, $places);

        $calendar = $data->calendar();
        $seasonDays = $data->seasonDays();
        assert($seasonDays !== null);
        $awardsOn = $data->awardsOn();
        $nights = LeagueWizardSeason::nights(
            $calendar,
            // "The day changes" is never a weekday: its days picked per week, the rest not known yet (RoundDay)
            array_map(static fn (LeagueWizardPlaceFormData $place, string $zone): array => [
                'weekday' => $place->fixedWeekday(),
                'startTime' => (string) $place->startTime,
                'timezone' => $zone,
                'days' => $data->pickedDays($place),
            ], $places, $zones),
        );

        $venues = array_map(static fn (LeagueWizardPlaceFormData $place): string => (string) LeaguePlaceName::normalize($place->name), $places);
        $placeNames = $this->placeNames($places, $venues);
        $rankedApart = $data->rankedApart();
        $sideOfPlace = $rankedApart !== [] ? $rankedApart : $sides;
        $shareRound = $data->groupsShareRound();

        /** @var array<string, array{id: UuidInterface, name: string, location: string, places: list<int>}> $events */
        $events = [];

        if ($sides !== [] && count($places) > 1) {
            $events[''] = ['id' => Uuid::uuid7(), 'name' => $state->name, 'location' => self::location(self::distinct($venues)), 'places' => array_keys($places)];
        } else {
            $severalVenues = count(self::distinct($venues)) > 1;

            foreach ($venues as $index => $venue) {
                $key = LeaguePlaceName::key($venue);
                $events[$key] ??= [
                    'id' => Uuid::uuid7(),
                    'name' => $severalVenues ? sprintf('%s - %s', $state->name, $venue) : $state->name,
                    'location' => $venue,
                    'places' => [],
                ];
                $events[$key]['places'][] = $index;
            }
        }

        $eventOfPlace = [];
        $namedByPlace = [];
        $eventMessages = [];
        $preview = [];

        foreach ($events as $event) {
            $days = [];
            $previewPlaces = [];

            foreach ($event['places'] as $placeIndex) {
                $eventOfPlace[$placeIndex] = $event['id'];
                $namedByPlace[$placeIndex] = count($event['places']) > 1;
                $placeNights = array_values(array_filter($nights, static fn (LeagueWizardNight $night): bool => $night->place === $placeIndex));
                $firstNight = $placeNights[0];
                $lastNight = $placeNights[count($placeNights) - 1];
                // A last night whose day is not known yet may be on the last day of its week
                $days = [...$days, $firstNight->day, $lastNight->dayKnown ? $lastNight->day : $lastNight->day->modify(sprintf('+%d days', RoundDay::DAYS_OF_WEEK - 1))];

                $previewPlaces[] = [
                    'name' => $placeNames[$placeIndex],
                    'side' => $sides[$placeIndex] ?? null,
                    'timezone' => $zones[$placeIndex],
                    'first' => RoundTimezone::toLocal($firstNight->startsAt, $zones[$placeIndex]),
                    'last' => RoundTimezone::toLocal($lastNight->startsAt, $zones[$placeIndex]),
                    'firstDayKnown' => $firstNight->dayKnown,
                    'lastDayKnown' => $lastNight->dayKnown,
                    'nights' => count($placeNights),
                ];
            }

            assert($days !== []);
            $eventMessages[] = $this->event($state, $event['id'], $event['name'], $event['location'], $data->country, min($days), max([...$days, ...($awardsOn !== null ? [$awardsOn] : [])]), $playerId, $notifyAdmin);
            // A night = an evening at a place (the groups of one evening are one night), as the review counts them
            $preview[] = ['name' => $event['name'], 'places' => $previewPlaces, 'nights' => array_sum(array_column($previewPlaces, 'nights'))];
        }

        $rounds = [];
        $weeks = [];
        /** @var array<string, list<string>> $roundsOfEvent */
        $roundsOfEvent = [];

        foreach ($nights as $night) {
            $weekRounds = [];

            foreach ($divisions === [] || $shareRound ? [null] : $divisions as $division) {
                $roundId = Uuid::uuid7();
                $rounds[] = new AddCompetitionRound(
                    roundId: $roundId,
                    competitionId: $eventOfPlace[$night->place]->toString(),
                    name: $this->roundName($night->week, $namedByPlace[$night->place] ? $placeNames[$night->place] : null, $division),
                    minutesLimit: $data->minutesLimit,
                    startsAt: $night->startsAt,
                    timezone: $zones[$night->place],
                    badgeBackgroundColor: null,
                    badgeTextColor: null,
                    category: $state->category,
                    dayKnown: $night->dayKnown,
                );
                // Every night knows its place and the place's side: ROSTER enters a team only into its own place's nights
                foreach ($shareRound ? $divisions : [$division] as $playing) {
                    $weekRounds[] = ['roundId' => $roundId->toString(), 'division' => $playing, 'place' => mb_substr($placeNames[$night->place], 0, LeagueWeekRound::PLACE_MAX_LENGTH), 'side' => $sideOfPlace[$night->place] ?? null];
                }

                $roundsOfEvent[$eventOfPlace[$night->place]->toString()][] = $roundId->toString();
            }

            $weeks[$night->week] = [...($weeks[$night->week] ?? []), ...$weekRounds];
        }

        $weekPlans = [];

        foreach ($calendar as $calendarWeek) {
            if ($calendarWeek->week !== null) {
                $weekPlans[] = new LeagueWizardWeekPlan($calendarWeek->startsOn, $weeks[$calendarWeek->week]);
            }
        }

        if ($awardsOn !== null) {
            $weekPlans[] = new LeagueWizardWeekPlan($awardsOn, [], name: $this->translator->trans('league_wizard.places.awards_week_name'), counts: false);
        }

        return new LeagueWizardPlacesPlan(
            message: new SetUpLeagueWizardPlaces(
                leagueId: $state->leagueId,
                actingPlayerId: $playerId,
                events: $eventMessages,
                rounds: $rounds,
                divisions: $divisions,
                sides: $rankedApart !== [] ? array_values(array_unique($rankedApart)) : $data->sideNames(),
                weeks: $weekPlans,
                eventDivisions: $shareRound ? self::eventDivisions($divisions, $roundsOfEvent) : [],
                sidesRankedApart: $rankedApart !== [],
            ),
            events: $preview,
            awardsNight: $awardsOn,
            weeks: $data->weeks,
            firstDay: $seasonDays['first'],
            lastDay: $seasonDays['last'],
            skippedWeeks: array_values(array_map(
                static fn (LeagueWizardCalendarWeek $week): DateTimeImmutable => $week->startsOn,
                array_filter($calendar, static fn (LeagueWizardCalendarWeek $week): bool => $week->week === null),
            )),
        );
    }

    /**
     * Every event gets the groups as its divisions, and each of its rounds takes all of them
     *
     * @param list<string> $divisions
     * @param array<string, list<string>> $roundsOfEvent
     *
     * @return list<SetCompetitionDivisions>
     */
    private static function eventDivisions(array $divisions, array $roundsOfEvent): array
    {
        $messages = [];

        foreach ($roundsOfEvent as $eventId => $roundIds) {
            $inputs = array_map(static fn (string $name): DivisionInput => new DivisionInput(Uuid::uuid7()->toString(), $name), $divisions);
            $messages[] = new SetCompetitionDivisions(
                competitionId: $eventId,
                divisions: $inputs,
                rounds: array_fill_keys($roundIds, array_map(static fn (DivisionInput $input): string => $input->id, $inputs)),
            );
        }

        return $messages;
    }

    /**
     * The places as the nights name them: a venue listed more than once carries its weekday ("Harbour Hall (Monday)", or
     * "The day changes")
     *
     * @param list<LeagueWizardPlaceFormData> $places
     * @param list<string> $venues their names, in the same order
     *
     * @return list<string>
     */
    private function placeNames(array $places, array $venues): array
    {
        $times = array_count_values(array_map(LeaguePlaceName::key(...), $venues));
        $weekdays = LeagueWizardWeekdays::names($this->translator->getLocale());

        $changes = $this->translator->trans('league_wizard.places.weekday_changes');

        return array_map(static fn (LeagueWizardPlaceFormData $place, string $venue): string => $times[LeaguePlaceName::key($venue)] > 1
            ? sprintf('%s (%s)', $venue, $place->fixedWeekday() !== null ? $weekdays[$place->fixedWeekday()] : $changes)
            : $venue, $places, $venues);
    }

    /**
     * @param list<string> $venues
     *
     * @return list<string> each venue once, its first spelling
     */
    private static function distinct(array $venues): array
    {
        $distinct = [];

        foreach ($venues as $venue) {
            $distinct[LeaguePlaceName::key($venue)] ??= $venue;
        }

        return array_values($distinct);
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
                locationCountryCode: $country,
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
