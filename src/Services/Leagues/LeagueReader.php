<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Query\GetLeagueParticipantEntrants;
use SpeedPuzzling\Web\Query\GetLeaguePuzzleExpectations;
use SpeedPuzzling\Web\Query\GetLeagueStructure;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Query\OfficialEntrantsView;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;
use SpeedPuzzling\Web\Results\League\LeagueGroupInput;
use SpeedPuzzling\Web\Results\League\LeagueHome;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueResult;
use SpeedPuzzling\Web\Results\League\LeagueRoundCell;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueUnlinkedEntry;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueViewPerson;
use SpeedPuzzling\Web\Results\League\LeagueViewRound;
use SpeedPuzzling\Web\Results\League\LeagueViewTeam;
use SpeedPuzzling\Web\Results\League\LeagueViewWeek;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\League\LeagueWeekCell;
use SpeedPuzzling\Web\Results\League\LeagueWeekInput;
use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Results\PublishedRoundEntrant;
use SpeedPuzzling\Web\Results\RoundResultEntry;
use SpeedPuzzling\Web\Services\CompetitionToolkit\StandingCalculator;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwardNeedsExpectations;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\StandingEntryInput;
use SpeedPuzzling\Web\Value\StandingRoundInput;

/**
 * Reads a league for its pages, JSON and API (docs/features/leagues/README.md "Contract", plan §3.2-§3.4):
 * - organiserView(): for a viewer with LEAGUE_EDIT (the caller checks it) - the warnings, the entries not in the league
 *   yet, removed teams and the tickets; a round is read as organiser (unpublished results too, GetRoundResultEntries)
 *   only when the viewer may COMPETITION_EDIT its event and something is recorded in it; any other round as public
 *   (published results only, OfficialEntrantsView), marked `readAsOrganiser = false`. `viewerPlayerId` null = the
 *   internal API (trusted). A week counts for a division once anything of its regular rounds is recorded.
 * - publicView(): only rounds of publicly visible events, entries through OfficialEntrantsView (the viewer's blocklist
 *   and private profiles applied - hidden teams ranked, then their rows dropped; `asGuest` = the cacheable guest view),
 *   no warnings, no removed teams, no puzzles of cells. A week counts for a division once every regular round mapped to
 *   it is published and of a public event (a draft event's round holds the week - §3.2.4). A league that is
 *   unpublished, or whose home is not public, is LeagueNotFound.
 *
 * Statements: GetLeagueStructure 1 + GetLeagueParticipantEntrants 1 + OfficialEntrantsView ≤ 2 (when any round is read
 * as public) + GetLeaguePuzzleExpectations 1 (only with an award that needs it) + GetRoundResultEntries per round read
 * as organiser (+ GetCompetitionPermissions once per request, cached) - LeagueReaderTest pins it.
 *
 * @phpstan-import-type LeagueStructureRound from GetLeagueStructure
 * @phpstan-type LeagueEntry array{ref: string, participantIds: list<string>, result: RoundEntryResult, puzzles: null|RoundEntryPuzzles, piecesCount: null|int, missingPieces: null|int, hidden: bool, people: list<LeagueViewPerson>}
 */
readonly class LeagueReader
{
    public function __construct(
        private GetLeagueStructure $getLeagueStructure,
        private GetLeagueParticipantEntrants $getLeagueParticipantEntrants,
        private GetLeaguePuzzleExpectations $getLeaguePuzzleExpectations,
        private GetRoundResultEntries $getRoundResultEntries,
        private OfficialEntrantsView $officialEntrantsView,
        private LeagueRulesResolver $leagueRulesResolver,
        private LeagueHomeAccess $leagueHomeAccess,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function organiserView(string $leagueId, null|string $viewerPlayerId): LeagueView
    {
        return $this->view($leagueId, organiser: true, viewerPlayerId: $viewerPlayerId, asGuest: false);
    }

    /**
     * @throws LeagueNotFound also for a league that is not public
     */
    public function publicView(string $leagueId, null|string $viewerPlayerId, bool $asGuest = false): LeagueView
    {
        return $this->view($leagueId, organiser: false, viewerPlayerId: $viewerPlayerId, asGuest: $asGuest);
    }

    private function view(string $leagueId, bool $organiser, null|string $viewerPlayerId, bool $asGuest): LeagueView
    {
        $structure = $this->getLeagueStructure->byId($leagueId);

        if ($organiser === false && ($structure['published'] === false || $structure['home_public'] === false)) {
            throw new LeagueNotFound();
        }

        $leagueId = strtolower($structure['id']);
        $rules = LeagueRules::fromArray($structure['rules']);
        $resolved = $this->leagueRulesResolver->resolve($rules);
        $category = RoundCategory::from($structure['category']);
        $read = $this->getLeagueParticipantEntrants->read($leagueId);
        $identity = $read['identity'];
        $warnings = [];

        $divisionIds = array_map(static fn (array $division): string => strtolower($division['id']), $structure['divisions']);
        $weekPositions = [];

        foreach ($structure['weeks'] as $week) {
            $weekPositions[strtolower($week['id'])] = $week['position'];
        }

        // The rounds this view shows, and how each is read
        /** @var array<string, bool> $asOrganiser competition id => read as organiser */
        $asOrganiser = [];
        /** @var array<string, array<string, list<null|string>>> $mapped round id => week id => the league divisions it is mapped to there */
        $mapped = [];
        /** @var array<string, LeagueStructureRound> $roundsById */
        $roundsById = [];
        $roundsOfWeek = [];
        /** @var array<string, array<string, list<string>>> $regularPuzzles division key => week id => puzzle ids */
        $regularPuzzles = [];
        /** @var array<string, array{regular: int, ready?: int}> $weekState week-division key => regular rounds, of them ready to count */
        $weekState = [];
        /** @var array<string, LeagueWeekLimit> $limits */
        $limits = [];

        foreach ($structure['rounds'] as $round) {
            $roundId = strtolower($round['round_id']);
            $weekId = strtolower($round['week_id']);
            $competitionId = strtolower($round['competition_id']);
            $mappedDivisions = $round['division_id'] !== null ? [strtolower($round['division_id'])] : ($divisionIds !== [] ? $divisionIds : [null]);

            if ($organiser === false && $round['public'] === false) {
                // Not shown, but a regular round of a non-public event holds its week publicly (§3.2.4)
                if ($round['make_up'] === false) {
                    foreach ($mappedDivisions as $divisionId) {
                        $weekState[LeagueInput::weekDivisionKey($weekId, $divisionId)]['regular'] = ($weekState[LeagueInput::weekDivisionKey($weekId, $divisionId)]['regular'] ?? 0) + 1;
                    }
                }

                continue;
            }

            $asOrganiser[$competitionId] ??= $organiser && $this->leagueHomeAccess->canEditCompetition($viewerPlayerId, $competitionId);
            $roundsById[$roundId] = $round;

            foreach ($mappedDivisions as $divisionId) {
                $mapped[$roundId][$weekId][] = $divisionId;
            }

            $roundsOfWeek[$weekId][$roundId] = new LeagueViewRound(
                roundId: $roundId,
                competitionId: $competitionId,
                competitionName: $round['competition_name'],
                competitionSlug: $round['competition_slug'],
                roundName: $round['round_name'],
                startsAt: $round['starts_at'],
                published: $round['published'],
                makeUp: $round['make_up'],
                divisionId: $round['division_id'] !== null ? strtolower($round['division_id']) : null,
                outsideHome: $round['in_home'] === false,
                readAsOrganiser: $asOrganiser[$competitionId],
            );

            if ($organiser && $round['in_home'] === false) {
                $warnings[] = new LeagueWarning(LeagueWarningKind::RoundOutsideHome, weekId: $weekId, roundId: $roundId);
            }

            if ($organiser && $round['public'] === false) {
                $warnings[] = new LeagueWarning(LeagueWarningKind::RoundNotPublic, weekId: $weekId, roundId: $roundId);
            }

            if ($round['make_up']) {
                continue;
            }

            // The organiser: anything recorded in a round read as organiser, published results in the others; publicly
            // published (the round is of a public event - the others were skipped above)
            $ready = $asOrganiser[$competitionId] ? $round['recorded'] : $round['published'];
            $noShowPieces = LeaguePieces::noShow($round['puzzle_format'], $round['puzzles_to_solve'], $round['pieces_total'], $round['pieces_by_round_puzzle']);

            foreach ($mappedDivisions as $divisionId) {
                $key = LeagueInput::weekDivisionKey($weekId, $divisionId);
                $weekState[$key]['regular'] = ($weekState[$key]['regular'] ?? 0) + 1;
                $weekState[$key]['ready'] = ($weekState[$key]['ready'] ?? 0) + ($ready ? 1 : 0);
                $regularPuzzles[(string) $divisionId][$weekId] = array_values(array_unique([...$regularPuzzles[(string) $divisionId][$weekId] ?? [], ...array_values($round['puzzle_by_round_puzzle'])]));

                // The largest limit among the week's regular rounds for the division, with that round's no-show pieces
                if ($round['minutes_limit'] !== null && ($limits[$key] ?? null)?->minutesLimit < $round['minutes_limit']) {
                    $limits[$key] = new LeagueWeekLimit($round['minutes_limit'], $noShowPieces, $rules->penaltySecondsPerPiece);
                }
            }
        }

        // Counting (§3.2.4): publicly every regular round published + public; the organiser anything recorded
        $counted = [];

        foreach ($weekState as $key => $state) {
            $ready = $state['ready'] ?? 0;
            $counted[$key] = $organiser ? $ready > 0 : $ready === $state['regular'];
        }

        // The entries of every round, as this view may read them
        $entries = $this->entries($roundsById, $asOrganiser, $organiser, $viewerPlayerId, $asGuest);

        $teams = $read['teams'];
        $cellDrafts = [];
        /** @var array<string, list<LeagueViewPerson>> $peopleOf "round id|team id" => people */
        $peopleOf = [];
        $hidden = [];
        $unlinked = [];

        foreach ($entries as $roundId => $roundEntries) {
            $round = $roundsById[$roundId];

            foreach ($mapped[$roundId] ?? [] as $weekId => $divisionsOfRound) {
                foreach ($roundEntries as $entry) {
                    $resolution = $identity->resolve($entry['ref'], $entry['participantIds'], $divisionsOfRound);

                    if ($resolution->outcome !== LeagueEntryResolution::TEAM) {
                        if ($organiser) {
                            $this->noteUnresolved($resolution, $entry, (string) $weekId, $roundId, $teams, $warnings, $unlinked);
                        }

                        continue;
                    }

                    $entrantId = (string) $resolution->entrantId;
                    $divisionId = $teams[$entrantId]['divisionId'] ?? null;

                    if ($organiser && $resolution->unlinkedParticipantIds !== []) {
                        $warnings[] = new LeagueWarning(LeagueWarningKind::PartnerNotLinked, weekId: (string) $weekId, entrantId: $entrantId, roundId: $roundId, participantIds: $resolution->unlinkedParticipantIds);
                    }

                    $puzzleId = self::cellPuzzle($round['puzzle_format'], $round['puzzle_by_round_puzzle'], $entry['puzzles']);
                    $cellWeek = $round['make_up']
                        ? LeagueMakeUpWeek::of((string) $weekId, $resolution->weekId, $puzzleId, $weekPositions, $regularPuzzles[(string) $divisionId] ?? [])
                        : (string) $weekId;
                    $score = StandingCalculator::scoreOf(
                        $resolved->roundRules,
                        new StandingRoundInput($roundId, $round['minutes_limit'], true, []),
                        new StandingEntryInput($entry['ref'], $entry['result'], null, $entry['piecesCount'], $entrantId, missingPieces: $entry['missingPieces']),
                    );

                    $cellDrafts[] = [
                        'week' => $cellWeek,
                        'round' => $roundId,
                        'division' => $divisionIds !== [] ? $divisionId : null,
                        'team' => $entrantId,
                        'score' => $score,
                        'makeUp' => $round['make_up'],
                        'substitute' => $resolution->withSubstitute,
                        'pieces' => $entry['piecesCount'],
                        'puzzle' => $puzzleId,
                        'ref' => $entry['ref'],
                    ];
                    $peopleOf[$roundId . '|' . $entrantId] = $entry['people'];

                    if ($entry['hidden'] && ($counted[LeagueInput::weekDivisionKey($cellWeek, $divisionIds !== [] ? $divisionId : null)] ?? false)) {
                        $hidden[$entrantId] = true;
                    }
                }
            }
        }

        // The usual times of the cells' puzzles - only when an award asks for them
        $expected = [];

        if (array_any($resolved->awards, static fn ($award): bool => $award->rule instanceof LeagueAwardNeedsExpectations)) {
            $expected = $this->getLeaguePuzzleExpectations->forPuzzles(array_values(array_filter(array_column($cellDrafts, 'puzzle'), is_string(...))), $category);
        }

        $cells = array_map(static fn (array $draft): LeagueRoundCell => new LeagueRoundCell(
            $draft['week'],
            $draft['round'],
            $draft['division'],
            $draft['team'],
            $draft['score'],
            $draft['makeUp'],
            $draft['substitute'],
            $draft['pieces'],
            $draft['puzzle'] !== null ? $expected[$draft['puzzle']] ?? null : null,
            $draft['puzzle'],
            $draft['ref'],
        ), $cellDrafts);

        $entrants = [];

        foreach ($teams as $id => $team) {
            if ($team['removed'] === false) {
                $entrants[$id] = new LeagueEntrantInput($id, $team['name'], $team['divisionId'], $team['groupId'], isset($hidden[$id]));
            }
        }

        $weekInputs = array_map(static fn (array $week): LeagueWeekInput => new LeagueWeekInput(
            id: strtolower($week['id']),
            position: $week['position'],
            name: $week['name'],
            countsAtAll: $week['counts'],
            counted: false,
            startsOn: $week['starts_on'],
        ), $structure['weeks']);
        $divisions = array_map(static fn (array $division): LeagueDivisionInput => new LeagueDivisionInput(strtolower($division['id']), $division['name']), $structure['divisions']);
        $groups = array_map(static fn (array $group): LeagueGroupInput => new LeagueGroupInput(strtolower($group['id']), $group['name']), $structure['groups']);

        $result = LeagueCalculator::compute($resolved, new LeagueInput($weekInputs, $divisions, $groups, $entrants, $cells, $limits, $counted));
        $result = $organiser
            ? new LeagueResult($result->tables, $result->groupTables, $result->awards, self::unique([...$result->warnings, ...$warnings]))
            : self::publicResult($result, $entrants);

        $viewTeams = [];
        $tickets = [];

        foreach ($teams as $id => $team) {
            if ($organiser === false && ($team['removed'] || isset($hidden[$id]))) {
                continue;
            }

            $viewTeams[$id] = new LeagueViewTeam($id, $team['name'], $team['divisionId'], $team['groupId'], $team['removed'], self::people($result, $id, $peopleOf));

            if ($organiser && isset($read['tickets'][$id])) {
                $tickets[$id] = $read['tickets'][$id];
            }
        }

        return new LeagueView(
            leagueId: $leagueId,
            name: $structure['name'],
            slug: $structure['slug'],
            category: $category,
            description: $structure['description'],
            rules: $rules,
            published: $structure['published'],
            home: $structure['series_id'] !== null
                ? new LeagueHome(LeagueHome::SERIES, strtolower($structure['series_id']), $structure['home_name'], $structure['home_slug'], $structure['home_organization_name'])
                : new LeagueHome(LeagueHome::ORGANIZATION, strtolower((string) $structure['organization_id']), $structure['home_name'], $structure['home_slug']),
            weeks: array_map(static fn (LeagueWeekInput $week): LeagueViewWeek => new LeagueViewWeek(
                id: $week->id,
                position: $week->position,
                label: $week->name,
                startsOn: $week->startsOn,
                counts: $week->countsAtAll,
                rounds: array_values($roundsOfWeek[$week->id] ?? []),
            ), $weekInputs),
            divisions: $divisions,
            groups: $groups,
            teams: $viewTeams,
            result: $result,
            unlinked: $organiser ? $unlinked : [],
            removedTeams: $organiser ? array_keys(array_filter($teams, static fn (array $team): bool => $team['removed'])) : [],
            tickets: $tickets,
        );
    }

    /**
     * Every shown round's entries, normalised: rounds of events the viewer may edit with anything recorded through
     * GetRoundResultEntries (unpublished results too), all others through OfficialEntrantsView (published only).
     *
     * @param array<string, LeagueStructureRound> $roundsById
     * @param array<string, bool> $asOrganiser
     * @return array<string, list<LeagueEntry>>
     */
    private function entries(array $roundsById, array $asOrganiser, bool $organiser, null|string $viewerPlayerId, bool $asGuest): array
    {
        $entries = [];
        $public = [];

        foreach ($roundsById as $roundId => $round) {
            if ($asOrganiser[strtolower($round['competition_id'])] ?? false) {
                if ($round['recorded']) {
                    $entries[$roundId] = array_map(fn (RoundResultEntry $entry): array => $this->organiserEntry($round, $entry, $viewerPlayerId), array_values(array_filter(
                        $this->getRoundResultEntries->forRound($roundId),
                        static fn (RoundResultEntry $entry): bool => $entry->resultEnteredAt !== null,
                    )));
                }

                continue;
            }

            if ($round['published']) {
                $public[$roundId] = RoundCategory::from($round['category']);
            }
        }

        if ($public === []) {
            return $entries;
        }

        foreach ($this->officialEntrantsView->forRounds($public, $viewerPlayerId, keepHidden: true, asGuest: $asGuest && $organiser === false) as $roundId => $official) {
            $round = $roundsById[$roundId];

            foreach ($official->entries as $entry) {
                $entries[$roundId][] = [
                    'ref' => $entry->ref->toString(),
                    'participantIds' => array_map(strtolower(...), $entry->participantIds),
                    'result' => $entry->result,
                    'puzzles' => $entry->puzzles,
                    'piecesCount' => LeaguePieces::ofEntry($round['puzzle_format'], $round['puzzles_to_solve'], $round['pieces_total'], $round['pieces_by_round_puzzle'], $entry->puzzles),
                    'missingPieces' => $entry->missingPieces,
                    'hidden' => $organiser === false && $entry->hiddenFromViewer,
                    'people' => array_map(self::publicPerson(...), $entry->entrants),
                ];
            }
        }

        return $entries;
    }

    /**
     * @param LeagueStructureRound $round
     * @return LeagueEntry
     */
    private function organiserEntry(array $round, RoundResultEntry $entry, null|string $viewerPlayerId): array
    {
        $members = $entry->members;
        $people = [];
        $participantIds = [];

        if ($members === [] && $entry->participantId !== null) {
            $participantIds[] = strtolower($entry->participantId);
            $people[] = self::publicPerson(OfficialEntrantsView::entrant($entry->name ?? '', $entry->country, $entry->playerId, $entry->playerCode, null, null, $entry->playerIsPrivate, $viewerPlayerId !== null ? strtolower($viewerPlayerId) : null));
        }

        foreach ($members as $member) {
            $participantIds[] = strtolower($member->participantId);
            $people[] = self::publicPerson(OfficialEntrantsView::entrant($member->name, $member->country, $member->playerId, $member->playerCode, null, null, $member->playerIsPrivate, $viewerPlayerId !== null ? strtolower($viewerPlayerId) : null));
        }

        return [
            'ref' => $entry->ref->toString(),
            'participantIds' => $participantIds,
            'result' => $entry->result,
            'puzzles' => $entry->puzzles,
            'piecesCount' => $round['puzzle_format'] === RoundPuzzleFormat::Pick->value ? $entry->piecesCount : $round['pieces_total'],
            'missingPieces' => $entry->missingPieces,
            'hidden' => false,
            'people' => $people,
        ];
    }

    private static function publicPerson(PublishedRoundEntrant $entrant): LeagueViewPerson
    {
        return new LeagueViewPerson(
            name: $entrant->playerName,
            country: $entrant->playerCountry?->name,
            playerCode: $entrant->playerId !== null ? $entrant->linkedPlayerCode : null,
            linkProfile: $entrant->playerId !== null,
        );
    }

    /**
     * The puzzle of a cell (J15): the round's puzzle for a one-puzzle round, the chosen one of a `pick` entry with
     * exactly one chosen, else none.
     *
     * @param array<string, string> $puzzleByRoundPuzzle
     */
    private static function cellPuzzle(string $puzzleFormat, array $puzzleByRoundPuzzle, null|RoundEntryPuzzles $puzzles): null|string
    {
        if ($puzzleFormat === RoundPuzzleFormat::Pick->value) {
            if ($puzzles === null || count($puzzles->items) !== 1) {
                return null;
            }

            $puzzleId = $puzzleByRoundPuzzle[strtolower($puzzles->items[0]->roundPuzzleId)] ?? null;

            return $puzzleId !== null ? strtolower($puzzleId) : null;
        }

        return count($puzzleByRoundPuzzle) === 1 ? strtolower((string) array_first($puzzleByRoundPuzzle)) : null;
    }

    /**
     * @param LeagueEntry $entry
     * @param array<string, array{name: string, divisionId: null|string, groupId: null|string, removed: bool}> $teams
     * @param list<LeagueWarning> $warnings
     * @param list<LeagueUnlinkedEntry> $unlinked
     */
    private function noteUnresolved(LeagueEntryResolution $resolution, array $entry, string $weekId, string $roundId, array $teams, array &$warnings, array &$unlinked): void
    {
        match ($resolution->outcome) {
            LeagueEntryResolution::CONFLICT => $warnings[] = new LeagueWarning(LeagueWarningKind::Conflict, weekId: $weekId, roundId: $roundId, participantIds: $entry['participantIds']),
            LeagueEntryResolution::WRONG_DIVISION => $warnings[] = new LeagueWarning(LeagueWarningKind::WrongDivision, weekId: $weekId, entrantId: $resolution->entrantId, roundId: $roundId, participantIds: $entry['participantIds']),
            LeagueEntryResolution::REMOVED_TEAM => $warnings[] = new LeagueWarning(LeagueWarningKind::RemovedTeam, weekId: $weekId, entrantId: $resolution->entrantId, roundId: $roundId),
            LeagueEntryResolution::UNLINKED => $entry['participantIds'] === []
                ? $warnings[] = new LeagueWarning(LeagueWarningKind::TeamWithoutPeople, weekId: $weekId, roundId: $roundId)
                : $unlinked[] = new LeagueUnlinkedEntry($weekId, $roundId, $entry['ref'], array_map(static fn (LeagueViewPerson $person): string => $person->name, $entry['people']), self::suggestions($entry['people'], $teams)),
            default => null,
        };
    }

    /**
     * Teams whose name folds like a person's name of the entry - a suggestion only, nothing links by name (§3.3).
     *
     * @param list<LeagueViewPerson> $people
     * @param array<string, array{name: string, divisionId: null|string, groupId: null|string, removed: bool}> $teams
     * @return list<string>
     */
    private static function suggestions(array $people, array $teams): array
    {
        $keys = array_map(static fn (LeagueViewPerson $person): string => ParticipantNameKey::of($person->name), $people);
        $suggestions = [];

        foreach ($teams as $id => $team) {
            $teamKey = ParticipantNameKey::of($team['name']);

            if ($team['removed'] === false && $teamKey !== '' && array_any($keys, static fn (string $key): bool => $key !== '' && (str_contains($teamKey, $key) || str_contains($key, $teamKey)))) {
                $suggestions[] = (string) $id;
            }
        }

        return $suggestions;
    }

    /**
     * The people of a team = the members of its kept cells, deduplicated (§3.2.9).
     *
     * @param array<string, list<LeagueViewPerson>> $peopleOf
     * @return list<LeagueViewPerson>
     */
    private static function people(LeagueResult $result, string $entrantId, array $peopleOf): array
    {
        $people = [];

        foreach ($result->tables as $table) {
            foreach ($table->rows as $row) {
                if ($row->entrantId !== $entrantId) {
                    continue;
                }

                foreach ($row->cells as $cell) {
                    if ($cell->roundId === null || $cell->dropped || $cell->value === null) {
                        continue;
                    }

                    foreach ($peopleOf[$cell->roundId . '|' . $entrantId] ?? [] as $person) {
                        $people[$person->name . '|' . $person->playerCode] ??= $person;
                    }
                }
            }
        }

        return array_values($people);
    }

    /**
     * The public result: hidden teams' rows dropped after ranking (never renumbered), no puzzles of cells, no warnings.
     *
     * @param array<string, LeagueEntrantInput> $entrants
     */
    private static function publicResult(LeagueResult $result, array $entrants): LeagueResult
    {
        $tables = array_map(static fn (LeagueTable $table): LeagueTable => new LeagueTable(
            divisionId: $table->divisionId,
            provisional: $table->provisional,
            weeksCounted: $table->weeksCounted,
            weeksCounting: $table->weeksCounting,
            rows: array_values(array_map(
                static fn (LeagueRow $row): LeagueRow => new LeagueRow(
                    $row->entrantId,
                    $row->rank,
                    $row->complete,
                    $row->total,
                    $row->played,
                    $row->kept,
                    array_map(static fn (LeagueWeekCell $cell): LeagueWeekCell => new LeagueWeekCell($cell->status, $cell->value, $cell->dropped, $cell->playedTwice, $cell->withSubstitute, $cell->roundId, null, $cell->makeUpForWeekId), $row->cells),
                ),
                array_filter($table->rows, static fn (LeagueRow $row): bool => ($entrants[$row->entrantId] ?? null)?->hiddenFromViewer !== true),
            )),
            format: $table->format,
        ), $result->tables);

        return new LeagueResult($tables, $result->groupTables, $result->awards);
    }

    /**
     * @param list<LeagueWarning> $warnings
     * @return list<LeagueWarning>
     */
    private static function unique(array $warnings): array
    {
        $unique = [];

        foreach ($warnings as $warning) {
            $unique[serialize($warning)] = $warning;
        }

        return array_values($unique);
    }
}
