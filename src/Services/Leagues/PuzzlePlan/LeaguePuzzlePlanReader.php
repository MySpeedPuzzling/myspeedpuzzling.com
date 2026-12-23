<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\LeaguePuzzleSetItem;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Query\GetLeagueParticipantEntrants;
use SpeedPuzzling\Web\Query\GetLeaguePuzzlePlanRows;
use SpeedPuzzling\Web\Query\GetLeagueStructure;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;
use SpeedPuzzling\Web\Results\League\LeaguePlanTeamsView;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanCell;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanNight;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanPuzzle;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanSet;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanTeam;
use SpeedPuzzling\Web\Services\Leagues\LeagueHomeAccess;
use SpeedPuzzling\Web\Services\Leagues\LeagueRoundRights;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\League\LeagueIdentity;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanCellState;

/**
 * Reads a league's puzzle plan for its organiser (docs/features/leagues/puzzle-plan.md) - the caller checks LEAGUE_EDIT;
 * a null viewer is the internal API or a handler (trusted). Four statements whatever the season's size, plus the
 * viewer's permissions.
 *
 * Read like LeagueReader's organiser view: the entries of a night only when the viewer may work with its results (LeagueRoundRights), or
 * its results are published on a public event. A puzzle kept secret by any night holding it, by its site-wide date, or
 * known only from nights the viewer cannot see, is told by its letter alone.
 *
 * @phpstan-import-type LeagueStructure from GetLeagueStructure
 * @phpstan-import-type LeagueStructureRound from GetLeagueStructure
 * @phpstan-import-type LeaguePlanEntry from GetLeaguePuzzlePlanRows
 * @phpstan-type PlanPuzzleFacts array{key: string, secret: bool, name: string, pieces: int, brand: null|string, image: null|string}
 * @phpstan-type PlanNightEntry array{result: bool, missed: bool, puzzleIds: list<string>, weekId: null|string}
 */
readonly final class LeaguePuzzlePlanReader
{
    // A night is over for a team without a result only once the others' results are in and the evening has passed
    private const string EVENING = '+12 hours';
    private const int COLOURS = 12;

    public function __construct(
        private GetLeagueStructure $getLeagueStructure,
        private GetLeagueParticipantEntrants $getLeagueParticipantEntrants,
        private GetLeaguePuzzlePlanRows $getLeaguePuzzlePlanRows,
        private LeagueHomeAccess $leagueHomeAccess,
        private LeagueRoundRights $leagueRoundRights,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function read(string $leagueId, null|string $viewerPlayerId): LeaguePuzzlePlan
    {
        $source = $this->source($leagueId);

        return LeaguePuzzlePlanChecks::checked($this->planOf($source, $viewerPlayerId))->withTeamsView($this->teamsView($source));
    }

    /**
     * Everything the plan is made of, whoever asks (four statements, one less with the participants at hand).
     *
     * @param null|array{identity: LeagueIdentity, teams: array<string, array{name: string, divisionId: null|string, groupId: null|string, removed: bool}>, ...} $participants GetLeagueParticipantEntrants::read()
     * @throws LeagueNotFound
     */
    public function source(string $leagueId, null|array $participants = null): LeaguePuzzlePlanSource
    {
        $structure = $this->getLeagueStructure->byId($leagueId);
        $participants ??= $this->getLeagueParticipantEntrants->read($leagueId);

        return new LeaguePuzzlePlanSource($structure, $participants['identity'], $participants['teams'], $this->getLeaguePuzzlePlanRows->stored($leagueId), $this->getLeaguePuzzlePlanRows->entries($leagueId));
    }

    /**
     * The plan as a viewer may read it, without its checks (copies in use, conflicts, what does not fit).
     */
    public function planOf(LeaguePuzzlePlanSource $source, null|string $viewerPlayerId): LeaguePuzzlePlan
    {
        $structure = $source->structure;
        $identity = $source->identity;
        $teams = $source->teams;
        $stored = $source->stored;
        $entriesOfRound = $source->entries;
        $now = $this->clock->now();

        $divisions = [];

        foreach ($structure['divisions'] as $division) {
            $divisions[strtolower($division['id'])] = $division['name'];
        }

        $sides = [];

        foreach ($structure['groups'] as $side) {
            $sides[strtolower($side['id'])] = $side['name'];
        }

        // A week that never counts and has no night to play (the wizard's awards night) is nothing to plan; a practice week
        // has nights and needs its puzzles like any other
        $weeksToPlay = [];

        foreach ($structure['rounds'] as $round) {
            if ($round['make_up'] === false) {
                $weeksToPlay[strtolower($round['week_id'])] = true;
            }
        }

        $weeks = [];

        foreach ($structure['weeks'] as $week) {
            if ($week['counts'] === false && isset($weeksToPlay[strtolower($week['id'])]) === false) {
                continue;
            }

            $weeks[strtolower($week['id'])] = ['position' => $week['position'], 'name' => $week['name'], 'startsOn' => $week['starts_on']];
        }

        $mayEdit = [];
        // The viewer edits its event or manages it in this league: named to them, also while the event is a draft
        $works = [];
        $readable = [];

        foreach ($structure['rounds'] as $round) {
            $competitionId = strtolower($round['competition_id']);
            $mayEdit[$competitionId] ??= $this->leagueHomeAccess->canEditCompetition($viewerPlayerId, $competitionId);
            $works[strtolower($round['round_id'])] = $this->leagueRoundRights->mayWorkWithResults($viewerPlayerId, $structure['id'], $round['round_id'], $competitionId);
            $readable[strtolower($round['round_id'])] = ($round['public'] && $round['published']) || $works[strtolower($round['round_id'])];
        }

        // The nights, and which divisions each is for
        $nights = [];
        $divisionsOfRound = [];
        $makeUpRounds = [];

        foreach ($structure['rounds'] as $round) {
            $roundId = strtolower($round['round_id']);
            $divisionsOfRound[$roundId] = array_values(array_unique([
                ...$divisionsOfRound[$roundId] ?? [],
                ...($round['division_id'] !== null ? [strtolower($round['division_id'])] : ($divisions !== [] ? array_map(strval(...), array_keys($divisions)) : [null])),
            ], SORT_REGULAR));

            if ($round['make_up']) {
                $makeUpRounds[$roundId] ??= strtolower($round['week_id']);
            } else {
                $nights[$roundId] ??= self::night($round, $mayEdit[strtolower($round['competition_id'])], $works[$roundId], $readable[$roundId], $now);
            }
        }

        // A round is one night: regular wherever it is mapped as one
        $makeUpRounds = array_diff_key($makeUpRounds, $nights);
        $entriesOfTeam = self::entriesOfTeams($structure['rounds'], $entriesOfRound, $identity, $divisionsOfRound, $readable);
        $planTeams = [];
        $withoutDivision = 0;

        foreach ($teams as $teamId => $team) {
            $divisionFits = $divisions === [] || ($team['divisionId'] !== null && isset($divisions[$team['divisionId']]));

            if ($team['removed']) {
                continue;
            }

            if ($divisionFits === false) {
                $withoutDivision++;
            } else {
                $planTeams[] = self::team((string) $teamId, $team, $weeks, $nights, $makeUpRounds, $divisionsOfRound, $entriesOfTeam[$teamId] ?? [], $stored['planned'], $sides, $now);
            }
        }

        $divisionOrder = array_flip(array_map(strval(...), array_keys($divisions)));
        $sideOrder = array_flip(array_values($sides));
        // Names stay in the order the teams were read (by name); the sort is stable
        usort($planTeams, static fn (LeaguePuzzlePlanTeam $one, LeaguePuzzlePlanTeam $other): int => [$divisionOrder[(string) $one->divisionId] ?? 0, $sideOrder[$one->evening] ?? 99, $one->evening] <=> [$divisionOrder[(string) $other->divisionId] ?? 0, $sideOrder[$other->evening] ?? 99, $other->evening]);

        $facts = self::puzzleFacts($structure, $stored['puzzles'], $works);
        $ofDivision = self::puzzlesOfDivisions($structure, $divisions, $divisionsOfRound);
        $saved = $stored['set'] !== [];
        $wholeLeague = match (true) {
            $divisions === [] => true,
            $saved => $stored['set'][0]['divisionId'] === null,
            // Not chosen yet: the same puzzles everywhere are one set, different ones a set per division
            default => array_all($ofDivision, static fn (array $puzzles): bool => array_diff($puzzles, array_first($ofDivision) ?? []) === [] && array_diff(array_first($ofDivision) ?? [], $puzzles) === []),
        };
        $plannedIds = array_values(array_unique(array_merge(...array_map(
            static fn (LeaguePuzzlePlanTeam $team): array => array_values(array_filter(array_map(static fn (LeaguePuzzlePlanCell $cell): null|string => $cell->puzzleId, $team->cells))),
            $planTeams,
        ))));
        $sets = static fn (bool $whole): array => self::sets($whole, $divisions, $stored['set'], $ofDivision, $structure['division_puzzles'], $facts, $plannedIds);

        return new LeaguePuzzlePlan(
            leagueId: strtolower($structure['id']),
            name: $structure['name'],
            category: match ($structure['category']) {
                'solo' => 'solo',
                'duo' => 'duo',
                default => 'team',
            },
            divisions: $divisions,
            weeks: $weeks,
            wholeLeague: $wholeLeague,
            setsSaved: $saved,
            sets: $sets($wholeLeague),
            otherSets: $divisions === [] ? [] : $sets($wholeLeague === false),
            nights: $nights,
            teams: $planTeams,
            teamsWithoutDivision: $withoutDivision,
        );
    }

    private function teamsView(LeaguePuzzlePlanSource $source): LeaguePlanTeamsView
    {
        $visibility = $source->structure['plan_visibility'];
        $public = $source->structure['published'] && $source->structure['home_public'];
        $plan = $visibility !== LeaguePlanVisibility::Organisers && $public ? $this->planOf($source, null) : null;

        $gaps = $plan !== null ? new TeamPuzzlesNow($source, $plan, $visibility, $this->clock->now())->gaps() : [];
        $teams = count($plan->teams ?? []);

        return new LeaguePlanTeamsView(
            $visibility,
            $public,
            $teams - array_sum($gaps),
            $teams,
            $gaps,
            $visibility !== LeaguePlanVisibility::Organisers ? $source->identity->participantsToConfirm() : [],
        );
    }

    /**
     * @param LeagueStructureRound $round
     */
    private static function night(array $round, bool $mayEdit, bool $works, bool $readable, DateTimeImmutable $now): LeaguePuzzlePlanNight
    {
        $competitionId = strtolower($round['competition_id']);
        $latestStart = RoundDay::latestStart($round['starts_at'], $round['day_known']);

        return new LeaguePuzzlePlanNight(
            roundId: strtolower($round['round_id']),
            weekId: strtolower($round['week_id']),
            competitionId: $competitionId,
            // An event the viewer neither works with nor could open is not named
            competitionName: $works || $round['public'] ? $round['competition_name'] : '',
            roundName: $works || $round['public'] ? $round['round_name'] : '',
            place: $round['place'],
            sideId: $round['side_id'],
            startsAt: $round['starts_at'],
            timezone: $round['timezone'],
            timeKnown: $round['time_known'],
            dayKnown: $round['day_known'],
            // A night with a day only is over with its day; a day not known yet = the last day of its week (RoundDay)
            started: $now >= ($round['time_known'] ? $latestStart : $latestStart->modify('+1 day')),
            recorded: $readable && $round['recorded'],
            mayEdit: $mayEdit,
            tablesKey: $competitionId . '|' . mb_strtolower((string) $round['place']) . '|' . $round['starts_at']->getTimestamp(),
            puzzleIds: array_map(static fn (array $puzzle): string => $puzzle['puzzle_id'], $round['puzzles']),
            puzzleFormat: $round['puzzle_format'],
            puzzlesToSolve: $round['puzzles_to_solve'],
        );
    }

    /**
     * What each team's entries say, by round: played or not, and the puzzles. An entry of nobody's, of a removed team or
     * of another division says nothing here.
     *
     * @param list<LeagueStructureRound> $rounds
     * @param array<string, list<LeaguePlanEntry>> $entriesOfRound
     * @param array<string, list<null|string>> $divisionsOfRound
     * @param array<string, bool> $readable
     * @return array<string, array<string, PlanNightEntry>> team id => round id => entry (the one with a result when there are two)
     */
    private static function entriesOfTeams(array $rounds, array $entriesOfRound, LeagueIdentity $identity, array $divisionsOfRound, array $readable): array
    {
        $ofTeam = [];
        $done = [];

        foreach ($rounds as $round) {
            $roundId = strtolower($round['round_id']);

            if (isset($done[$roundId]) || $readable[$roundId] === false) {
                continue;
            }

            $done[$roundId] = true;

            foreach ($entriesOfRound[$roundId] ?? [] as $entry) {
                $resolution = $identity->resolve($entry['ref'], $entry['participantIds'], $divisionsOfRound[$roundId]);

                if ($resolution->outcome !== LeagueEntryResolution::TEAM || $resolution->entrantId === null) {
                    continue;
                }

                $played = $entry['recorded'] && $entry['didNotStart'] === false;
                // "Pick K of N": the puzzles on record. Otherwise everybody solved all of the round's puzzles
                $puzzleIds = $entry['roundPuzzleIds'] !== [] || $round['puzzle_format'] === 'pick'
                    ? array_values(array_filter(array_map(static fn (string $id): null|string => isset($round['puzzle_by_round_puzzle'][$id]) ? strtolower($round['puzzle_by_round_puzzle'][$id]) : null, $entry['roundPuzzleIds'])))
                    : ($played ? array_map(static fn (array $puzzle): string => $puzzle['puzzle_id'], $round['puzzles']) : []);
                $known = $ofTeam[$resolution->entrantId][$roundId] ?? null;

                if ($known === null || ($known['result'] === false && ($played || $puzzleIds !== []))) {
                    $ofTeam[$resolution->entrantId][$roundId] = [
                        'result' => $played || $puzzleIds !== [],
                        'missed' => $entry['recorded'] && $entry['didNotStart'],
                        'puzzleIds' => $puzzleIds,
                        'weekId' => $resolution->weekId !== null ? strtolower($resolution->weekId) : null,
                    ];
                }
            }
        }

        return $ofTeam;
    }

    /**
     * A team's places: its night of every week - the one it is entered in, else its side's, else the only one, else the
     * one at the place it plays at - with the recorded puzzle or the planned one. A make-up fills the missed place it
     * makes up for: the week set by hand, else the place that kept this puzzle, else the week the night is in.
     *
     * @param array{name: string, divisionId: null|string, groupId: null|string, removed: bool} $team
     * @param array<string, array{position: int, name: null|string, startsOn: null|DateTimeImmutable}> $weeks
     * @param array<string, LeaguePuzzlePlanNight> $nights
     * @param array<string, string> $makeUpRounds round id => week id
     * @param array<string, list<null|string>> $divisionsOfRound
     * @param array<string, PlanNightEntry> $entries by round id
     * @param array<string, array{puzzleId: string, byHand: bool}> $planned
     * @param array<string, string> $sides
     */
    private static function team(string $teamId, array $team, array $weeks, array $nights, array $makeUpRounds, array $divisionsOfRound, array $entries, array $planned, array $sides, DateTimeImmutable $now): LeaguePuzzlePlanTeam
    {
        /** @var array<string, list<LeaguePuzzlePlanNight>> $choices by week */
        $choices = [];
        $severalPlaces = false;
        $places = [];

        foreach ($nights as $roundId => $night) {
            if (in_array($team['divisionId'], $divisionsOfRound[$roundId], true)) {
                $choices[$night->weekId][] = $night;

                if (isset($entries[$roundId])) {
                    $places[self::placeKey($night)] = ($places[self::placeKey($night)] ?? 0) + 1;
                }
            }
        }

        foreach ($choices as $ofWeek) {
            $severalPlaces = $severalPlaces || count($ofWeek) > 1;
        }

        arsort($places);
        $place = array_key_first($places);
        $cells = [];
        $unknown = [];
        $alsoHad = [];
        $secondRoundIds = [];
        $evening = $team['groupId'] !== null && $severalPlaces ? $sides[$team['groupId']] ?? '' : '';

        foreach (array_keys($weeks) as $weekId) {
            $weekId = (string) $weekId;
            $ofWeek = $choices[$weekId] ?? [];

            if ($ofWeek === []) {
                continue;
            }

            $entered = array_values(array_filter($ofWeek, static fn (LeaguePuzzlePlanNight $night): bool => isset($entries[$night->roundId])));
            usort($entered, static fn (LeaguePuzzlePlanNight $one, LeaguePuzzlePlanNight $other): int => $entries[$other->roundId]['result'] <=> $entries[$one->roundId]['result']);
            $ofSide = $team['groupId'] !== null ? array_values(array_filter($ofWeek, static fn (LeaguePuzzlePlanNight $night): bool => $night->sideId === $team['groupId'])) : [];
            $candidates = $ofSide !== [] ? $ofSide : $ofWeek;
            $atPlace = array_values(array_filter($candidates, static fn (LeaguePuzzlePlanNight $night): bool => self::placeKey($night) === $place));
            $night = $entered[0] ?? (count($candidates) === 1 ? $candidates[0] : (count($atPlace) === 1 ? $atPlace[0] : null));

            if ($night === null) {
                $unknown[] = $weekId;

                continue;
            }

            foreach (array_slice($entered, 1) as $second) {
                array_push($alsoHad, ...$entries[$second->roundId]['puzzleIds']);

                if ($second->recorded === false && $entries[$second->roundId]['result'] === false && $entries[$second->roundId]['missed'] === false) {
                    $secondRoundIds[] = $second->roundId;
                }
            }

            if ($evening === '' && $severalPlaces && ($team['groupId'] === null || !isset($sides[$team['groupId']]))) {
                $evening = $night->place ?? $night->competitionName;
            }

            $entry = $entries[$night->roundId] ?? null;
            $plan = $planned[$teamId . '|' . $night->roundId] ?? null;
            $state = match (true) {
                $entry !== null && $entry['result'] => LeaguePuzzlePlanCellState::Played,
                $entry !== null && $entry['missed'] => LeaguePuzzlePlanCellState::Missed,
                $night->started === false => LeaguePuzzlePlanCellState::Upcoming,
                $night->recorded && $now >= $night->latestStartsAt()->modify(self::EVENING) => LeaguePuzzlePlanCellState::Missed,
                default => LeaguePuzzlePlanCellState::Waiting,
            };
            $puzzleIds = $entry !== null && $state === LeaguePuzzlePlanCellState::Played ? $entry['puzzleIds'] : [];
            $cells[$weekId] = new LeaguePuzzlePlanCell(
                weekId: $weekId,
                roundId: $night->roundId,
                state: $state,
                puzzleId: $state === LeaguePuzzlePlanCellState::Played ? $puzzleIds[0] ?? null : $plan['puzzleId'] ?? null,
                byHand: $state !== LeaguePuzzlePlanCellState::Played && ($plan['byHand'] ?? false),
            );
            array_push($alsoHad, ...array_slice($puzzleIds, 1));
        }

        foreach ($makeUpRounds as $roundId => $mappedWeekId) {
            $entry = $entries[$roundId] ?? null;

            if ($entry === null || $entry['result'] === false) {
                continue;
            }

            $puzzleId = $entry['puzzleIds'][0] ?? null;
            $missed = array_filter($cells, static fn (LeaguePuzzlePlanCell $cell): bool => $cell->state === LeaguePuzzlePlanCellState::Missed);
            $kept = array_key_first(array_filter($missed, static fn (LeaguePuzzlePlanCell $cell): bool => $puzzleId !== null && $cell->puzzleId === $puzzleId));
            $weekId = match (true) {
                $entry['weekId'] !== null && isset($missed[$entry['weekId']]) => $entry['weekId'],
                $kept !== null => $kept,
                isset($missed[$mappedWeekId]) => $mappedWeekId,
                default => null,
            };

            if ($weekId === null) {
                array_push($alsoHad, ...$entry['puzzleIds']);

                continue;
            }

            $cells[$weekId] = new LeaguePuzzlePlanCell($weekId, $cells[$weekId]->roundId, LeaguePuzzlePlanCellState::Played, $puzzleId, madeUp: true);
            array_push($alsoHad, ...array_slice($entry['puzzleIds'], 1));
        }

        return new LeaguePuzzlePlanTeam($teamId, $team['name'], $team['divisionId'], $evening, $cells, $unknown, array_values(array_unique($alsoHad)), $secondRoundIds);
    }

    private static function placeKey(LeaguePuzzlePlanNight $night): string
    {
        return $night->competitionId . '|' . mb_strtolower((string) $night->place);
    }

    /**
     * What may be said of every puzzle on the nights, in a set or planned.
     *
     * @param LeagueStructure $structure
     * @param array<string, array{name: string, pieces: int, brand: null|string, image: null|string, hidden: bool}> $stored
     * @param array<string, bool> $works by round id
     * @return array<string, PlanPuzzleFacts> by puzzle id, in the order of the nights
     */
    private static function puzzleFacts(array $structure, array $stored, array $works): array
    {
        $facts = [];
        $seen = [];
        $imageHidden = [];

        foreach ($structure['rounds'] as $round) {
            $visible = $works[strtolower($round['round_id'])] || $round['public'];

            foreach ($round['puzzles'] as $puzzle) {
                $id = $puzzle['puzzle_id'];
                $facts[$id] ??= ['key' => $puzzle['round_puzzle_id'], 'secret' => false, 'name' => $puzzle['name'], 'pieces' => $puzzle['pieces'], 'brand' => $puzzle['brand'], 'image' => null];
                $facts[$id]['secret'] = $facts[$id]['secret'] || $puzzle['hidden'];
                $facts[$id]['image'] ??= $puzzle['image'];
                $imageHidden[$id] = ($imageHidden[$id] ?? false) || $puzzle['image_hidden'];
                $seen[$id] = ($seen[$id] ?? false) || $visible;
            }
        }

        foreach ($stored as $id => $puzzle) {
            $id = (string) $id;
            $facts[$id] ??= ['key' => $id, 'secret' => false, 'name' => $puzzle['name'], 'pieces' => $puzzle['pieces'], 'brand' => $puzzle['brand'], 'image' => $puzzle['image']];
            $facts[$id]['secret'] = $facts[$id]['secret'] || $puzzle['hidden'];
        }

        foreach ($facts as $id => $fact) {
            $id = (string) $id;
            $secret = $fact['secret'] || ($seen[$id] ?? true) === false;
            $facts[$id] = [
                'key' => $secret ? $fact['key'] : $id,
                'secret' => $secret,
                'name' => $fact['name'],
                'pieces' => $fact['pieces'],
                'brand' => $fact['brand'],
                'image' => $secret || ($imageHidden[$id] ?? false) ? null : $fact['image'],
            ];
        }

        return $facts;
    }

    /**
     * The puzzles on each division's nights, in the season's order ('' = a league without divisions).
     *
     * @param LeagueStructure $structure
     * @param array<string, string> $divisions
     * @param array<string, list<null|string>> $divisionsOfRound
     * @return array<string, list<string>>
     */
    private static function puzzlesOfDivisions(array $structure, array $divisions, array $divisionsOfRound): array
    {
        $ofDivision = array_fill_keys($divisions !== [] ? array_keys($divisions) : [''], []);

        foreach ($structure['rounds'] as $round) {
            foreach ($divisionsOfRound[strtolower($round['round_id'])] as $divisionId) {
                if (isset($ofDivision[(string) $divisionId])) {
                    foreach ($round['puzzles'] as $puzzle) {
                        $ofDivision[(string) $divisionId][$puzzle['puzzle_id']] = $puzzle['puzzle_id'];
                    }
                }
            }
        }

        return array_map(array_values(...), $ofDivision);
    }

    /**
     * The sets one way or the other: the saved ones, else the saved ones turned around (one set copied to every
     * division; the divisions' sets put together), else the puzzles on the nights with the usual number of copies.
     *
     * @param array<string, string> $divisions
     * @param list<array{divisionId: null|string, puzzleId: string, copies: int}> $saved
     * @param array<string, list<string>> $ofDivision
     * @param array<string, bool> $shown the organiser's "Puzzles this season" choices
     * @param array<string, PlanPuzzleFacts> $facts
     * @param list<string> $plannedIds
     * @return array<string, LeaguePuzzlePlanSet>
     */
    private static function sets(bool $wholeLeague, array $divisions, array $saved, array $ofDivision, array $shown, array $facts, array $plannedIds): array
    {
        $sets = [];

        foreach ($wholeLeague ? [''] : array_map(strval(...), array_keys($divisions)) as $setKey) {
            $copies = [];

            foreach ($saved as $item) {
                if ($wholeLeague || $item['divisionId'] === null || $item['divisionId'] === $setKey) {
                    $copies[$item['puzzleId']] = max($copies[$item['puzzleId']] ?? 0, $item['copies']);
                }
            }

            $onNights = $wholeLeague ? array_values(array_unique(array_merge(...array_values($ofDivision)))) : $ofDivision[$setKey] ?? [];

            if ($saved === []) {
                foreach ($onNights as $puzzleId) {
                    if ($wholeLeague || ($shown[$setKey . '|' . $puzzleId] ?? true)) {
                        $copies[$puzzleId] = LeaguePuzzleSetItem::DEFAULT_COPIES;
                    }
                }
            }

            $inSet = [];
            $others = [];
            $number = 0;

            foreach (array_unique([...array_map(strval(...), array_keys($copies)), ...$onNights, ...$plannedIds]) as $puzzleId) {
                $fact = $facts[$puzzleId] ?? null;

                if ($fact === null) {
                    continue;
                }

                $puzzle = new LeaguePuzzlePlanPuzzle(
                    id: $puzzleId,
                    key: $fact['key'],
                    letter: self::letter($number),
                    copies: $copies[$puzzleId] ?? 0,
                    secret: $fact['secret'],
                    name: $fact['secret'] ? null : $fact['name'],
                    image: $fact['image'],
                    pieces: $fact['secret'] ? null : $fact['pieces'],
                    brand: $fact['secret'] ? null : $fact['brand'],
                    colour: $number % self::COLOURS + 1,
                );
                $number++;

                if ($puzzle->copies > 0) {
                    $inSet[$puzzleId] = $puzzle;
                } else {
                    $others[$puzzleId] = $puzzle;
                }
            }

            $sets[$setKey] = new LeaguePuzzlePlanSet($wholeLeague ? null : $setKey, $wholeLeague ? null : $divisions[$setKey] ?? null, $inSet, $others);
        }

        return $sets;
    }

    /**
     * A, B, … Z, AA, AB, …
     */
    private static function letter(int $number): string
    {
        $letter = '';

        do {
            $letter = chr(65 + $number % 26) . $letter;
            $number = intdiv($number, 26) - 1;
        } while ($number >= 0);

        return $letter;
    }
}
