<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueDivisionEventDivision;
use SpeedPuzzling\Web\Repository\CompetitionDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueDivisionEventDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Value\League\LeaguePlaceName;

/**
 * Which league division an event division is (moving-divisions.md Part 1, `league_division_event_division`): an event
 * division the league does not map yet is mapped to the league division of the same name or short label - compared by
 * the one normaliser (LeaguePlaceName::key(): spaces and case ignored), and only when exactly one league division
 * matches. A league division without a short mark takes the mapped event division's short label. Never changes a
 * mapping the league has (the organiser's choice on the divisions page) and never writes anything of the event.
 *
 * Called inside league handlers (under LeagueLock): when divisions come from the event is switched on, when divisions
 * are saved and when nights are added - each passes what it changed, as the unit of work holds it before the flush.
 */
readonly final class LeagueEventDivisionMapping
{
    public function __construct(
        private LeagueDivisionEventDivisionRepository $leagueDivisionEventDivisionRepository,
        private CompetitionDivisionRepository $competitionDivisionRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<LeagueDivision> $divisions the league's divisions as they will be
     * @param list<Competition> $competitions the events to map - besides those of the league's nights
     * @param array<string, true> $removedDivisionIds league divisions the change removes (their mappings go with them)
     *
     * @return int the mappings made
     */
    public function fill(League $league, array $divisions, array $competitions = [], array $removedDivisionIds = []): int
    {
        if ($divisions === []) {
            return 0;
        }

        $events = [];

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            $events[$weekRound->round->competition->id->toString()] = $weekRound->round->competition;
        }

        foreach ($competitions as $competition) {
            $events[$competition->id->toString()] = $competition;
        }

        $mapped = [];

        // A mapping of a division removed in the same save goes with it (the delete cascades) - its event division is
        // free again: removing "Liga 3" and adding a new "Liga 3" maps it to the new one. Re-pointed rather than made
        // anew, since the unit of work inserts before the cascading delete runs (one mapping per event division)
        $freed = [];

        foreach ($this->leagueDivisionEventDivisionRepository->ofLeague($league) as $mapping) {
            if (isset($removedDivisionIds[$mapping->leagueDivision->id->toString()])) {
                $freed[$mapping->competitionDivision->id->toString()] = $mapping;
            } else {
                $mapped[$mapping->competitionDivision->id->toString()] = true;
            }
        }

        $byId = [];

        foreach ($divisions as $division) {
            if (!isset($removedDivisionIds[$division->id->toString()])) {
                $byId[$division->id->toString()] = $division;
            }
        }

        $made = 0;

        foreach ($events as $competition) {
            foreach ($this->competitionDivisionRepository->ofCompetition($competition) as $eventDivision) {
                if (isset($mapped[$eventDivision->id->toString()])) {
                    continue;
                }

                $match = self::match(
                    array_map(static fn (LeagueDivision $division): array => ['id' => $division->id->toString(), 'name' => $division->name, 'shortName' => $division->shortName], array_values($byId)),
                    $eventDivision->name,
                    $eventDivision->shortName,
                );

                if ($match === null) {
                    continue;
                }

                $division = $byId[$match];

                if (isset($freed[$eventDivision->id->toString()])) {
                    $freed[$eventDivision->id->toString()]->mapTo($division);
                } else {
                    $this->leagueDivisionEventDivisionRepository->save(new LeagueDivisionEventDivision(Uuid::uuid7(), $league, $division, $eventDivision, $this->clock->now()));
                }

                $mapped[$eventDivision->id->toString()] = true;
                $made++;

                if ($division->shortName === null && $eventDivision->shortName !== null) {
                    $division->changeShortName($eventDivision->shortName);
                }
            }
        }

        return $made;
    }

    /**
     * Which league division each event division is (moving-divisions.md Part 1): every division of the events holding a
     * night of the league, mapped or not (`leagueDivisionId` null) - the divisions page and the internal API.
     *
     * @return list<array{competitionId: string, competitionName: string, eventDivisionId: string, name: string, shortName: null|string, leagueDivisionId: null|string}>
     */
    public function listed(League $league): array
    {
        $mapped = [];

        foreach ($this->leagueDivisionEventDivisionRepository->ofLeague($league) as $mapping) {
            $mapped[$mapping->competitionDivision->id->toString()] = $mapping->leagueDivision->id->toString();
        }

        $events = [];

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            $events[$weekRound->round->competition->id->toString()] = $weekRound->round->competition;
        }

        $list = [];

        foreach ($events as $competition) {
            foreach ($this->competitionDivisionRepository->ofCompetition($competition) as $division) {
                $list[] = [
                    'competitionId' => $competition->id->toString(),
                    'competitionName' => $competition->name,
                    'eventDivisionId' => $division->id->toString(),
                    'name' => $division->name,
                    'shortName' => $division->shortName,
                    'leagueDivisionId' => $mapped[$division->id->toString()] ?? null,
                ];
            }
        }

        return $list;
    }

    /**
     * The league division an event division is by its name or short label - null when none or several match.
     *
     * @param list<array{id: string, name: string, shortName: null|string}> $leagueDivisions
     */
    public static function match(array $leagueDivisions, string $name, null|string $shortName): null|string
    {
        $keys = array_values(array_filter([LeaguePlaceName::key($name), LeaguePlaceName::key($shortName)], static fn (string $key): bool => $key !== ''));
        $matches = [];

        foreach ($leagueDivisions as $division) {
            $own = array_filter([LeaguePlaceName::key($division['name']), LeaguePlaceName::key($division['shortName'])], static fn (string $key): bool => $key !== '');

            if (array_intersect($own, $keys) !== []) {
                $matches[$division['id']] = true;
            }
        }

        return count($matches) === 1 ? (string) array_key_first($matches) : null;
    }
}
