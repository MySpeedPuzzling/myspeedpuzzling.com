<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Query\GetLeagueParticipantEntrants;
use SpeedPuzzling\Web\Query\GetLeaguePuzzleExpectations;
use SpeedPuzzling\Web\Query\GetLeagueRoundEntries;
use SpeedPuzzling\Web\Query\GetLeagueStructure;
use SpeedPuzzling\Web\Query\OfficialEntrantsView;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueDivisionPuzzle;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;
use SpeedPuzzling\Web\Results\League\LeagueGroupInput;
use SpeedPuzzling\Web\Results\League\LeagueHome;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueNightPuzzles;
use SpeedPuzzling\Web\Results\League\LeaguePart;
use SpeedPuzzling\Web\Results\League\LeagueParticipantPerson;
use SpeedPuzzling\Web\Results\League\LeaguePuzzleTime;
use SpeedPuzzling\Web\Results\League\LeagueResult;
use SpeedPuzzling\Web\Results\League\LeagueRoundCell;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueSeasonPuzzle;
use SpeedPuzzling\Web\Results\League\LeagueSeasonPuzzles;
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
use SpeedPuzzling\Web\Results\League\LeagueWeekRanking;
use SpeedPuzzling\Web\Results\League\LeagueWeekRankingRow;
use SpeedPuzzling\Web\Results\PublishedRoundEntrant;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\CompetitionToolkit\StandingCalculator;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwardNeedsExpectations;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\LeagueField;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\League\LeagueIdentity;
use SpeedPuzzling\Web\Value\League\LeaguePartKind;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueSideTables;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use SpeedPuzzling\Web\Value\ParticipantNames\PublicNames;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryLineUp;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\StandingEntryInput;
use SpeedPuzzling\Web\Value\StandingRoundInput;

/**
 * Reads a league for its pages, JSON and API (docs/features/leagues/README.md "Contract", plan §3.2-§3.4):
 * - organiserView(): for a viewer with LEAGUE_EDIT (the caller checks it) - the warnings, the entries not in the league
 *   yet, removed teams and the tickets. A round is read as organiser (unpublished results too, GetLeagueRoundEntries)
 *   only when the viewer may COMPETITION_EDIT its event or manages the league (LeagueRoundRights); every other round goes through exactly the public gate (shown
 *   and read only when its event is public, published results only, the viewer's blocklist - a hidden entry keeps its
 *   score, its people are not shown), marked `readAsOrganiser = false`. `viewerPlayerId` null = the internal API
 *   (trusted). A week counts for a division once anything of its regular rounds is ready; the nights not recorded yet
 *   are `waiting_for_night` and their teams' cells `waiting`.
 * - publicView(): only rounds of publicly visible events, entries through OfficialEntrantsView (the viewer's blocklist
 *   and private profiles applied - hidden teams ranked, then their rows dropped; `asGuest` = the cacheable guest view),
 *   no warnings, no removed teams, no puzzles of cells; each team's people from day one - who played its kept cells, then
 *   its own participants of the public events as the event page lists them (roster()). A week counts for a division once every regular round mapped to
 *   it is published with something recorded and of a public event (a published night without any result holds it) (a draft event's round holds the week - §3.2.4). A league that is
 *   unpublished, or whose home is not public, is LeagueNotFound.
 *
 * Statements - a flat number, whatever the season's size: GetLeagueStructure 1 + GetLeagueParticipantEntrants 1 +
 * GetLeagueRoundEntries 1 (rounds read as organiser) + OfficialEntrantsView ≤ 2 (rounds read as public) +
 * GetLeaguePuzzleExpectations 1 (only with an award that needs it) + GetCompetitionPermissions (organiser view, cached per
 * request) - LeagueReaderTest pins it. "Puzzles this season" (seasonPuzzles()) rides on GetLeagueStructure - no statement more.
 *
 * @phpstan-import-type LeagueStructureRound from GetLeagueStructure
 * @phpstan-import-type LeagueStructure from GetLeagueStructure
 * @phpstan-type LeagueEntry array{ref: string, participantIds: list<string>, result: RoundEntryResult, puzzles: null|RoundEntryPuzzles, piecesCount: null|int, missingPieces: null|int, lineUp: null|RoundEntryLineUp, hidden: bool, people: list<LeagueViewPerson>, eventDivisionId: null|string}
 */
readonly class LeagueReader
{
    public function __construct(
        private GetLeagueStructure $getLeagueStructure,
        private GetLeagueParticipantEntrants $getLeagueParticipantEntrants,
        private GetLeaguePuzzleExpectations $getLeaguePuzzleExpectations,
        private GetLeagueRoundEntries $getLeagueRoundEntries,
        private OfficialEntrantsView $officialEntrantsView,
        private LeagueRulesResolver $leagueRulesResolver,
        private LeagueRoundRights $leagueRoundRights,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function organiserView(string $leagueId, null|string $viewerPlayerId, null|string $part = null): LeagueView
    {
        return $this->view($leagueId, organiser: true, viewerPlayerId: $viewerPlayerId, asGuest: false, part: $part);
    }

    /**
     * `$preview` = the organisers' preview of an unpublished league (LeagueDetailController - the caller asked
     * LEAGUE_EDIT): the public view as it will be, without the "is it public" refusal.
     *
     * @throws LeagueNotFound also for a league that is not public (unless `$preview`)
     */
    public function publicView(string $leagueId, null|string $viewerPlayerId, bool $asGuest = false, bool $preview = false, null|string $part = null, null|int $week = null): LeagueView
    {
        return $this->view($leagueId, organiser: false, viewerPlayerId: $viewerPlayerId, asGuest: $asGuest, preview: $preview, part: $part ?? '', rankedWeek: $week);
    }

    private function view(string $leagueId, bool $organiser, null|string $viewerPlayerId, bool $asGuest, bool $preview = false, null|string $part = null, null|int $rankedWeek = null): LeagueView
    {
        $structure = $this->getLeagueStructure->byId($leagueId);

        if ($organiser === false && $preview === false && ($structure['published'] === false || $structure['home_public'] === false)) {
            throw new LeagueNotFound();
        }

        // A week that neither counts nor has a night (the wizard's awards night) has nothing to show in any table - the
        // weeks page and the wizard read it themselves
        $weeksWithNights = array_fill_keys(array_column($structure['rounds'], 'week_id'), true);
        $structure['weeks'] = array_values(array_filter($structure['weeks'], static fn (array $week): bool => $week['counts'] || isset($weeksWithNights[$week['id']])));

        $leagueId = strtolower($structure['id']);
        $rules = LeagueRules::fromArray($structure['rules']);
        $category = RoundCategory::from($structure['category']);
        $read = $this->getLeagueParticipantEntrants->read($leagueId, withPeople: $organiser === false, asGuest: $asGuest);
        $identity = $read['identity'];
        $warnings = [];

        $divisionIds = array_map(static fn (array $division): string => strtolower($division['id']), $structure['divisions']);
        $resolved = $this->leagueRulesResolver->resolve($rules, $divisionIds);
        // A league shown in parts (side-tables.md): from here on the season is the part's. Without a part asked for the
        // organiser's pages (teams, puzzles, links) read the whole league, as always
        $parts = LeagueParts::of($rules, $resolved, $structure['groups'], count($structure['divisions']));
        $shownPart = $part !== null ? LeagueParts::choose($parts, $part) : null;

        if ($organiser && $rules->sideTables === LeagueSideTables::Own && count($structure['groups']) >= 2) {
            foreach ($structure['rounds'] as $round) {
                if ($round['side_id'] === null) {
                    $warnings[] = new LeagueWarning(LeagueWarningKind::NightWithoutSide, weekId: strtolower($round['week_id']), roundId: strtolower($round['round_id']));
                }
            }
        }

        // Who a result belongs to is asked with the divisions its night really has, in every part: a team is a team of its
        // division also in the table of everybody, which has none
        /** @var array<string, array<string, list<null|string>>> $identityDivisions round id => week id => divisions */
        $identityDivisions = [];

        foreach ($structure['rounds'] as $round) {
            $roundId = strtolower($round['round_id']);
            $weekId = strtolower($round['week_id']);
            $identityDivisions[$roundId][$weekId] = array_values(array_unique([...$identityDivisions[$roundId][$weekId] ?? [], ...self::mappedDivisions($round, $divisionIds)]));
        }

        // A puzzle another part's night still keeps secret stays secret in every part
        $allRounds = $structure['rounds'];

        if ($shownPart !== null) {
            $structure = LeagueParts::structure($shownPart, $structure);
            $rules = LeagueParts::rules($shownPart, $rules, $resolved);
            $divisionIds = array_map(static fn (array $division): string => strtolower($division['id']), $structure['divisions']);
            $resolved = $this->leagueRulesResolver->resolve($rules, $divisionIds);
        }

        $weekPositions = [];

        foreach ($structure['weeks'] as $week) {
            $weekPositions[strtolower($week['id'])] = $week['position'];
        }

        // Every mapping's facts that show nothing: the regular puzzles per division and week (make-up placement, the same
        // in both views) and which (week, division) has regular rounds at all (the division's season - S2)
        /** @var array<string, array<string, list<string>>> $regularPuzzles division key => week id => puzzle ids */
        $regularPuzzles = [];
        /** @var array<string, array<string, true>> $regularDivisionsOfWeek week id => division key => true */
        $regularDivisionsOfWeek = [];

        foreach ($structure['rounds'] as $round) {
            if ($round['make_up']) {
                continue;
            }

            $weekId = strtolower($round['week_id']);

            foreach (self::mappedDivisions($round, $divisionIds) as $divisionId) {
                $regularPuzzles[(string) $divisionId][$weekId] = array_values(array_unique([...$regularPuzzles[(string) $divisionId][$weekId] ?? [], ...array_values($round['puzzle_by_round_puzzle'])]));
                $regularDivisionsOfWeek[$weekId][(string) $divisionId] = true;
            }
        }

        $outsideSeason = [];

        foreach ($structure['weeks'] as $week) {
            $weekId = strtolower($week['id']);

            foreach ($divisionIds !== [] ? $divisionIds : [null] as $divisionId) {
                if (isset($regularDivisionsOfWeek[$weekId]) && !isset($regularDivisionsOfWeek[$weekId][(string) $divisionId])) {
                    $outsideSeason[LeagueInput::weekDivisionKey($weekId, $divisionId)] = true;
                }
            }
        }

        // The rounds this view shows, and how each is read. A round is read as organiser only when the viewer may
        // COMPETITION_EDIT its event or manages this league (LeagueRoundRights); every other round - in the organiser view too - goes through the public gate
        // (published results of a public event, the viewer's blocklist), and one of a non-public event is not shown
        // but holds its week
        /** @var array<string, bool> $asOrganiser round id => read as organiser */
        $asOrganiser = [];
        /** @var array<string, array<string, array<string, array{divisionId: null|string, makeUp: bool}>>> $mapped round id => week id => mappings */
        $mapped = [];
        /** @var array<string, LeagueStructureRound> $roundsById */
        $roundsById = [];
        /** @var array<string, array<string, array{round: LeagueStructureRound, divisionIds: list<null|string>, makeUp: bool, makeUpDivisionIds: list<null|string>}>> $roundsOfWeek */
        $roundsOfWeek = [];
        /** @var array<string, array{regular: int, ready: int, publicPending: int, waiting: list<string>}> $weekState week-division key => regular rounds, of them ready to count, of the others those read through the public gate, those read as organiser not recorded yet */
        $weekState = [];
        /** @var array<string, LeagueWeekLimit> $limits */
        $limits = [];

        foreach ($structure['rounds'] as $round) {
            $roundId = strtolower($round['round_id']);
            $weekId = strtolower($round['week_id']);
            $competitionId = strtolower($round['competition_id']);
            $mappedDivisions = self::mappedDivisions($round, $divisionIds);
            $asOrganiser[$roundId] ??= $organiser && $this->leagueRoundRights->mayWorkWithResults($viewerPlayerId, $leagueId, $roundId, $competitionId);
            $readsAsOrganiser = $asOrganiser[$roundId];

            if ($readsAsOrganiser === false && $round['public'] === false) {
                // Not shown (no event name, no round), but a regular round of a non-public event holds its week
                foreach ($round['make_up'] ? [] : $mappedDivisions as $divisionId) {
                    $key = LeagueInput::weekDivisionKey($weekId, $divisionId);
                    $weekState[$key] ??= ['regular' => 0, 'ready' => 0, 'publicPending' => 0, 'waiting' => []];
                    $weekState[$key]['regular']++;
                    $weekState[$key]['publicPending']++;
                }

                if ($organiser) {
                    $warnings[] = new LeagueWarning(LeagueWarningKind::RoundNotPublic, weekId: $weekId);
                }

                continue;
            }

            $roundsById[$roundId] = $round;

            foreach ($mappedDivisions as $divisionId) {
                $mapped[$roundId][$weekId][(string) $divisionId] = ['divisionId' => $divisionId, 'makeUp' => $round['make_up']];
            }

            $roundsOfWeek[$weekId][$roundId] ??= ['round' => $round, 'divisionIds' => [], 'makeUp' => $round['make_up'], 'makeUpDivisionIds' => []];
            $roundsOfWeek[$weekId][$roundId]['divisionIds'] = array_values(array_unique([...$roundsOfWeek[$weekId][$roundId]['divisionIds'], ...$mappedDivisions]));

            if ($round['make_up']) {
                $roundsOfWeek[$weekId][$roundId]['makeUpDivisionIds'] = array_values(array_unique([...$roundsOfWeek[$weekId][$roundId]['makeUpDivisionIds'], ...$mappedDivisions]));
            }
            $roundsOfWeek[$weekId][$roundId]['makeUp'] = $roundsOfWeek[$weekId][$roundId]['makeUp'] && $round['make_up'];

            if ($organiser && $round['in_home'] === false) {
                $warnings[] = new LeagueWarning(LeagueWarningKind::RoundOutsideHome, weekId: $weekId, roundId: $roundId);
            }

            if ($organiser && $round['public'] === false) {
                $warnings[] = new LeagueWarning(LeagueWarningKind::RoundNotPublic, weekId: $weekId, roundId: $roundId);
            }

            if ($round['make_up']) {
                continue;
            }

            // Ready: anything recorded in a round read as organiser; published results otherwise (its event is public -
            // above) - and something recorded: a published night without any result (it did not take place, or was
            // published by mistake) holds its week in both views, never a week every team missed
            $ready = $readsAsOrganiser ? $round['recorded'] : $round['published'] && $round['recorded'];
            $noShowPieces = LeaguePieces::noShow($round['puzzle_format'], $round['puzzles_to_solve'], $round['pieces_total'], $round['pieces_by_round_puzzle']);

            foreach ($mappedDivisions as $divisionId) {
                $key = LeagueInput::weekDivisionKey($weekId, $divisionId);
                $weekState[$key] ??= ['regular' => 0, 'ready' => 0, 'publicPending' => 0, 'waiting' => []];
                $weekState[$key]['regular']++;
                $weekState[$key]['ready'] += $ready ? 1 : 0;

                if ($ready === false && $readsAsOrganiser) {
                    $weekState[$key]['waiting'][] = $roundId;
                } elseif ($ready === false) {
                    $weekState[$key]['publicPending']++;
                }

                // The largest limit among the week's regular rounds for the division, with that round's no-show pieces
                if ($round['minutes_limit'] !== null && ($limits[$key] ?? null)?->minutesLimit < $round['minutes_limit']) {
                    $limits[$key] = new LeagueWeekLimit($round['minutes_limit'], $noShowPieces, $rules->penaltySecondsPerPiece);
                }
            }
        }

        // Counting (§3.2.4): publicly every regular round ready; the organiser once anything is and every round read
        // through the public gate is (a draft or unpublished night of an event they do not edit holds the week, as
        // publicly) - their own nights not recorded yet are "waiting for <night>" and their teams wait
        $counted = [];
        $waiting = [];
        // Points by the place in the whole round (moving-divisions.md Part 7): a place is known once everybody's night is
        // in, so a week counts for a division when it counts for all of them - as in the table of everybody
        $wholeWeek = [];

        foreach ($resolved->scoresWholeRound() ? $weekState : [] as $key => $state) {
            [$weekId] = explode('|', $key);
            $sum = $wholeWeek[$weekId] ?? ['regular' => 0, 'ready' => 0, 'publicPending' => 0, 'waiting' => []];
            $wholeWeek[$weekId] = [
                'regular' => $sum['regular'] + $state['regular'],
                'ready' => $sum['ready'] + $state['ready'],
                'publicPending' => $sum['publicPending'] + $state['publicPending'],
                'waiting' => [...$sum['waiting'], ...$state['waiting']],
            ];
        }

        foreach ($weekState as $key => $state) {
            [$weekId] = explode('|', $key);
            $of = $wholeWeek[$weekId] ?? $state;
            $counted[$key] = $organiser ? $of['ready'] > 0 && $of['publicPending'] === 0 : $of['ready'] === $of['regular'];

            if ($organiser && $counted[$key] && $of['waiting'] !== []) {
                $waiting[$key] = true;

                foreach ($state['waiting'] as $roundId) {
                    $warnings[] = new LeagueWarning(LeagueWarningKind::WaitingForNight, weekId: $weekId, roundId: $roundId);
                }
            }
        }

        // The entries of every round, as this view may read them
        $entries = $this->entries($roundsById, $asOrganiser, $organiser, $viewerPlayerId, $asGuest);

        $teams = $read['teams'];
        $cellDrafts = [];
        /** @var array<string, list<LeagueViewPerson>> $peopleOf "round id|team id" => people */
        $peopleOf = [];
        $hidden = [];
        $unlinked = [];
        // Divisions from the event (moving-divisions.md Part 1): a result counts in the division its entry had there
        $fromEvent = $rules->divisionsFromEvent() && $divisionIds !== [];
        /** @var array<string, int> $withoutDivision "kind|week id|round id" => results that count nowhere */
        $withoutDivision = [];

        foreach ($entries as $roundId => $roundEntries) {
            $round = $roundsById[$roundId];

            foreach ($mapped[$roundId] ?? [] as $weekId => $mappings) {
                $divisionsOfRound = array_values(array_map(static fn (array $mapping): null|string => $mapping['divisionId'], $mappings));

                foreach ($roundEntries as $entry) {
                    $resolution = $identity->resolve($entry['ref'], $entry['participantIds'], $identityDivisions[$roundId][$weekId] ?? $divisionsOfRound);
                    // Divisions from the event: the division the entry had at the event, if the night is mapped to it; an
                    // entry without one (or with one the league maps to no division of the night) counts on a night of one
                    // division
                    $eventDivision = null;

                    if ($fromEvent) {
                        $mappedDivision = $entry['eventDivisionId'] !== null ? $structure['event_divisions'][$entry['eventDivisionId']] ?? null : null;
                        $eventDivision = match (true) {
                            $mappedDivision !== null && in_array($mappedDivision, $divisionsOfRound, true) => $mappedDivision,
                            count($divisionsOfRound) === 1 => $divisionsOfRound[0],
                            default => null,
                        };
                    }

                    if ($resolution->outcome !== LeagueEntryResolution::TEAM) {
                        if ($organiser) {
                            $this->noteUnresolved($resolution, $entry, (string) $weekId, $roundId, $teams, $warnings, $unlinked, $eventDivision);
                        }

                        continue;
                    }

                    $entrantId = (string) $resolution->entrantId;
                    $divisionId = $divisionIds !== [] ? $teams[$entrantId]['divisionId'] ?? null : null;

                    if ($fromEvent) {
                        $divisionId = $eventDivision;

                        if ($divisionId === null) {
                            if ($organiser) {
                                $kind = $entry['eventDivisionId'] === null ? LeagueWarningKind::ResultWithoutDivision : LeagueWarningKind::EventDivisionNotMapped;
                                $withoutDivision[$kind->value . '|' . $weekId . '|' . $roundId] = ($withoutDivision[$kind->value . '|' . $weekId . '|' . $roundId] ?? 0) + 1;
                            }

                            continue;
                        }
                    }

                    if ($organiser && $resolution->unlinkedParticipantIds !== []) {
                        $warnings[] = new LeagueWarning(LeagueWarningKind::PartnerNotLinked, weekId: (string) $weekId, entrantId: $entrantId, roundId: $roundId, participantIds: $resolution->unlinkedParticipantIds);
                    }

                    $puzzleId = self::cellPuzzle($round['puzzle_format'], $round['puzzle_by_round_puzzle'], $entry['puzzles']);
                    // A make-up per mapping (the team's division's), not per round
                    $makeUp = ($mappings[(string) $divisionId] ?? array_first($mappings))['makeUp'] ?? false;
                    $cellWeek = $makeUp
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
                        'makeUp' => $makeUp,
                        // The league's "Played with a substitute" (link or override) and the result's own mark mean one thing
                        'substitute' => $resolution->withSubstitute || $entry['lineUp'] === RoundEntryLineUp::Substitute,
                        'oneMissing' => $entry['lineUp'] === RoundEntryLineUp::OneMissing,
                        'pieces' => $entry['piecesCount'],
                        'puzzle' => $puzzleId,
                        'ref' => $entry['ref'],
                        'hidden' => $entry['hidden'],
                    ];
                    // An entry hidden from the viewer keeps its score; its people are never shown
                    $peopleOf[$roundId . '|' . $entrantId] = $entry['hidden'] ? [] : $entry['people'];

                    if ($organiser === false && $entry['hidden'] && ($counted[LeagueInput::weekDivisionKey($cellWeek, $divisionIds !== [] ? $divisionId : null)] ?? false)) {
                        $hidden[$entrantId] = true;
                    }
                }
            }
        }

        foreach ($withoutDivision as $key => $count) {
            [$kind, $weekId, $roundId] = explode('|', $key);
            $warnings[] = new LeagueWarning(LeagueWarningKind::from($kind), weekId: $weekId, roundId: $roundId, count: $count);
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
            $draft['oneMissing'],
        ), $cellDrafts);

        $entrants = [];

        foreach ($teams as $id => $team) {
            if ($team['removed'] === false) {
                $entrants[$id] = new LeagueEntrantInput($id, $team['name'], $team['divisionId'], $team['groupId'], isset($hidden[$id]));
            }
        }

        if ($shownPart !== null) {
            $teams = self::teamsOfPart($shownPart, $teams, array_map(static fn (array $draft): array => ['round' => $draft['round'], 'team' => $draft['team']], $cellDrafts), $structure['rounds']);
            $entrants = array_map(
                static fn (LeagueEntrantInput $entrant): LeagueEntrantInput => new LeagueEntrantInput(
                    $entrant->id,
                    $entrant->name,
                    $shownPart->kind === LeaguePartKind::Everybody ? null : $entrant->divisionId,
                    $shownPart->kind === LeaguePartKind::Side ? null : $teams[$entrant->id]['groupId'],
                    $entrant->hiddenFromViewer,
                ),
                array_intersect_key($entrants, $teams),
            );
        }

        $weekInputs = array_map(static fn (array $week): LeagueWeekInput => new LeagueWeekInput(
            id: strtolower($week['id']),
            position: $week['position'],
            name: $week['name'],
            countsAtAll: $week['counts'],
            counted: false,
            startsOn: $week['starts_on'],
        ), $structure['weeks']);
        $divisions = array_map(static fn (array $division): LeagueDivisionInput => new LeagueDivisionInput(strtolower($division['id']), $division['name'], $division['short_name']), $structure['divisions']);
        $groups = array_map(static fn (array $group): LeagueGroupInput => new LeagueGroupInput(strtolower($group['id']), $group['name']), $structure['groups']);

        $result = LeagueCalculator::compute($resolved, new LeagueInput($weekInputs, $divisions, $groups, $entrants, $cells, $limits, $counted, $waiting, $outsideSeason));
        $weekRanking = $rankedWeek !== null && $shownPart?->kind === LeaguePartKind::Everybody
            ? self::weekRanking($rankedWeek, $structure['weeks'], $result, $cells, $entrants, $resolved)
            : null;
        $result = $organiser
            ? new LeagueResult($result->tables, $result->groupTables, $result->awards, self::unique([...$result->warnings, ...$warnings]), $result->overall)
            : self::publicResult($result, $entrants);

        $viewTeams = [];
        $tickets = [];
        $rosterOf = $organiser ? [] : self::roster($identity, $read['people'], $asGuest ? null : $viewerPlayerId);

        foreach ($teams as $id => $team) {
            if ($organiser === false && ($team['removed'] || isset($hidden[$id]))) {
                continue;
            }

            $viewTeams[$id] = new LeagueViewTeam($id, $team['name'], $team['divisionId'], $team['groupId'], $team['removed'], self::people($result, $id, $peopleOf, $rosterOf[$id] ?? []));

            if ($organiser && isset($read['tickets'][$id])) {
                $tickets[$id] = $read['tickets'][$id];
            }
        }

        $removedTeams = array_map(static fn (array $team): true => true, array_filter($teams, static fn (array $team): bool => $team['removed']));
        $puzzles = self::seasonPuzzles($structure, $allRounds, $roundsById, $cellDrafts, $divisionIds, $organiser, $viewTeams, $removedTeams);

        return new LeagueView(
            leagueId: $leagueId,
            name: $structure['name'],
            slug: $structure['slug'],
            category: $category,
            description: $structure['description'],
            rules: $rules,
            published: $structure['published'],
            home: $structure['series_id'] !== null
                ? new LeagueHome(LeagueHome::SERIES, strtolower($structure['series_id']), $structure['home_name'], $structure['home_slug'], $organiser || $structure['home_organization_public'] ? $structure['home_organization_name'] : null, $structure['home_public'])
                : new LeagueHome(LeagueHome::ORGANIZATION, strtolower((string) $structure['organization_id']), $structure['home_name'], $structure['home_slug'], publiclyVisible: $structure['home_public']),
            weeks: array_map(static fn (LeagueWeekInput $week): LeagueViewWeek => new LeagueViewWeek(
                id: $week->id,
                position: $week->position,
                label: $week->name,
                startsOn: $week->startsOn,
                counts: $week->countsAtAll,
                rounds: array_values(array_map(static fn (array $shown): LeagueViewRound => new LeagueViewRound(
                    roundId: strtolower($shown['round']['round_id']),
                    competitionId: strtolower($shown['round']['competition_id']),
                    competitionName: $shown['round']['competition_name'],
                    competitionSlug: $shown['round']['competition_slug'],
                    roundName: $shown['round']['round_name'],
                    startsAt: $shown['round']['starts_at'],
                    published: $shown['round']['published'],
                    makeUp: $shown['makeUp'],
                    divisionId: $shown['divisionIds'][0] ?? null,
                    outsideHome: $shown['round']['in_home'] === false,
                    readAsOrganiser: $asOrganiser[strtolower($shown['round']['round_id'])] ?? false,
                    recorded: $shown['round']['recorded'],
                    divisionIds: $shown['divisionIds'],
                    makeUpDivisionIds: $shown['makeUpDivisionIds'],
                    place: $shown['round']['place'],
                    sideId: $shown['round']['side_id'],
                    timezone: $shown['round']['timezone'],
                    startTimeKnown: $shown['round']['time_known'],
                    dayKnown: $shown['round']['day_known'],
                ), $roundsOfWeek[$week->id] ?? [])),
            ), $weekInputs),
            divisions: $divisions,
            groups: $groups,
            teams: $viewTeams,
            result: $result,
            unlinked: $organiser ? $unlinked : [],
            removedTeams: $organiser ? array_keys(array_filter($teams, static fn (array $team): bool => $team['removed'])) : [],
            tickets: $tickets,
            identity: $organiser ? $identity : null,
            puzzles: $puzzles,
            parts: $parts,
            part: $shownPart,
            weekRanking: $weekRanking,
        );
    }

    /**
     * The teams a part shows, each with its side: a side's table is of who plays there - its own teams and
     * everybody else who played one of its nights (ranked with the people they sat with, that night only);
     * a team without a side (solo players are often given none) belongs where it played most.
     *
     * @param array<string, array{name: string, divisionId: null|string, groupId: null|string, removed: bool}> $teams by id
     * @param list<array{round: string, team: string}> $cellDrafts
     * @param list<LeagueStructureRound> $rounds
     *
     * @return array<string, array{name: string, divisionId: null|string, groupId: null|string, removed: bool}>
     */
    private static function teamsOfPart(LeaguePart $part, array $teams, array $cellDrafts, array $rounds): array
    {
        $sideOfRound = [];
        $played = [];

        foreach ($rounds as $round) {
            $sideOfRound[strtolower($round['round_id'])] = $round['side_id'] !== null ? strtolower($round['side_id']) : null;
        }

        foreach ($cellDrafts as $draft) {
            $side = $sideOfRound[$draft['round']] ?? null;

            if ($side !== null) {
                $played[$draft['team']][$side] = ($played[$draft['team']][$side] ?? 0) + 1;
            }
        }

        $shown = [];

        foreach ($teams as $id => $team) {
            $nights = $played[$id] ?? [];

            if ($part->kind === LeaguePartKind::Side && $nights === [] && $team['groupId'] !== $part->sideId) {
                continue;
            }

            if ($team['groupId'] === null && $nights !== []) {
                $team['groupId'] = (string) array_search(max($nights), $nights, true);
            }

            $shown[$id] = $team;
        }

        return $shown;
    }

    /**
     * One counted date of the table of everybody by place (LeagueWeekRanking) - null for a date that does not count yet.
     * Made of the results the table itself counts, each placed in the field it earned its points in: a night with a
     * substitute that does not count is not here, and where the puzzles differ, a place is one among everybody who
     * solved the same puzzle (as LeagueCalculator scores it).
     *
     * @param list<array{id: string, position: int, name: null|string, starts_on: null|\DateTimeImmutable, counts: bool}> $weeks
     * @param LeagueResult $result before anybody is left out for the viewer
     * @param list<LeagueRoundCell> $cells
     * @param array<string, LeagueEntrantInput> $entrants
     */
    private static function weekRanking(int $position, array $weeks, LeagueResult $result, array $cells, array $entrants, LeagueResolvedRules $rules): null|LeagueWeekRanking
    {
        $week = array_find($weeks, static fn (array $week): bool => $week['position'] === $position);
        $table = $result->tables[0] ?? null;

        if ($week === null || $table === null || in_array(strtolower($week['id']), $table->countedWeekIds, true) === false) {
            return null;
        }

        $weekId = strtolower($week['id']);
        /** @var array<string, non-empty-list<LeagueRoundCell>> $played "team id|week id|round id" => its results */
        $played = [];

        foreach ($cells as $cell) {
            $played[$cell->entrantId . '|' . $cell->weekId . '|' . $cell->roundId][] = $cell;
        }

        /** @var array<string, array<string, LeagueRoundCell>> $used week id => team id => the result the table counts */
        $used = [];
        $values = [];

        foreach ($table->rows as $row) {
            foreach ($row->cells as $ofWeek => $shown) {
                $results = $played[$row->entrantId . '|' . $ofWeek . '|' . $shown->roundId] ?? null;

                if ($results !== null) {
                    $used[(string) $ofWeek][$row->entrantId] = LeagueCalculator::bestCell($results, $rules->roundRules->order);
                }
            }

            $values[$row->entrantId] = ($row->cells[$weekId] ?? null)?->value;
        }

        $ofDate = $used[$weekId] ?? [];
        $weekField = array_values(array_map(static fn (LeagueRoundCell $cell): StandingRoundScore => $cell->score, $ofDate));
        $mode = $rules->scoringFor(null);
        $byPuzzle = [];

        if ($mode->rule->comparesInField($mode->params) && array_all($ofDate, static fn (LeagueRoundCell $cell): bool => $cell->puzzleId !== null)) {
            foreach ($used as $ofWeek) {
                foreach ($ofWeek as $cell) {
                    if ($cell->puzzleId !== null) {
                        $byPuzzle[strtolower($cell->puzzleId)][] = $cell->score;
                    }
                }
            }
        }

        $rows = [];
        $placedByPuzzle = false;

        foreach ($ofDate as $entrantId => $cell) {
            $field = $byPuzzle[strtolower((string) $cell->puzzleId)] ?? $weekField;
            $placedByPuzzle = $placedByPuzzle || count($field) !== count($weekField);

            // Hidden from the viewer: ranked, never shown
            if ($cell->score->result === null || $entrants[$entrantId]->hiddenFromViewer) {
                continue;
            }

            $rows[] = new LeagueWeekRankingRow((string) $entrantId, LeagueField::place($cell->score, $field), $cell->score->result, $values[$entrantId] ?? null);
        }

        usort($rows, static fn (LeagueWeekRankingRow $a, LeagueWeekRankingRow $b): int => $a->rank <=> $b->rank ?: strcasecmp($entrants[$a->entrantId]->name, $entrants[$b->entrantId]->name));

        return new LeagueWeekRanking($weekId, $position, $rows, $placedByPuzzle);
    }

    /**
     * "Puzzles this season" (league-division-puzzles, LeagueDivisionPuzzles): the nights this view shows (a draft
     * event's night only to who edits it) with their divisions and puzzles, the view's cells as results (publicly:
     * published nights of public events only), the organiser's choices. A puzzle any round still keeps secret is left out
     * for EVERY viewer, organisers included (never relax this - SecretPuzzleRoutesTest); its picture is kept back while
     * any round keeps it (RoundPuzzlesVisibleNow's rule, GetLeagueStructure). Publicly, with the setting on, the fastest
     * teams of each division per puzzle by the score the league counts (finished results only) - only teams this view
     * shows, never an entry hidden from the viewer.
     *
     * @param LeagueStructure $structure
     * @param list<LeagueStructureRound> $allRounds the whole league's, whatever part is shown - what is still secret
     * @param array<string, LeagueStructureRound> $roundsById the rounds this view shows
     * @param list<array{week: string, round: string, division: null|string, team: string, score: \SpeedPuzzling\Web\Results\StandingRoundScore, makeUp: bool, substitute: bool, oneMissing: bool, pieces: null|int, puzzle: null|string, ref: string, hidden: bool}> $cellDrafts
     * @param list<string> $divisionIds
     * @param array<string, LeagueViewTeam> $viewTeams
     * @param array<array-key, true> $removedTeams team id => true
     */
    private static function seasonPuzzles(array $structure, array $allRounds, array $roundsById, array $cellDrafts, array $divisionIds, bool $organiser, array $viewTeams, array $removedTeams): LeagueSeasonPuzzles
    {
        $divisionKeys = $divisionIds !== [] ? $divisionIds : [''];
        /** @var array<string, array{divisionIds: list<string>, puzzleIds: list<string>}> $nights */
        $nights = [];
        /** @var array<string, int> $nightOrder */
        $nightOrder = [];
        // The event pages' rule for everybody, organisers included (an early reveal would be a disaster): a puzzle hidden
        // by any round holding it is left out, its picture kept back when any round keeps it
        $hiddenSomewhere = [];
        $imageHiddenSomewhere = [];
        /** @var array<string, array{name: string, pieces: int, brand: null|string, image: null|string, rounds: list<string>, usual_time: null|int, solved_times: int}> $display */
        $display = [];

        foreach ($allRounds as $round) {
            foreach ($round['puzzles'] as $puzzle) {
                $puzzleId = $puzzle['puzzle_id'];
                $hiddenSomewhere[$puzzleId] = ($hiddenSomewhere[$puzzleId] ?? false) || $puzzle['hidden'];
                $imageHiddenSomewhere[$puzzleId] = ($imageHiddenSomewhere[$puzzleId] ?? false) || $puzzle['image_hidden'];
            }
        }

        foreach ($structure['rounds'] as $round) {
            $roundId = strtolower($round['round_id']);
            $nightOrder[$roundId] ??= count($nightOrder);

            foreach ($round['puzzles'] as $puzzle) {
                $puzzleId = $puzzle['puzzle_id'];
                $display[$puzzleId] ??= ['name' => $puzzle['name'], 'pieces' => $puzzle['pieces'], 'brand' => $puzzle['brand'], 'image' => null, 'rounds' => [], 'usual_time' => $puzzle['usual_time'], 'solved_times' => $puzzle['solved_times']];
                $display[$puzzleId]['image'] ??= $puzzle['image'];

                if (isset($roundsById[$roundId])) {
                    $display[$puzzleId]['rounds'][] = $roundId;
                }
            }

            if (!isset($roundsById[$roundId])) {
                continue;
            }

            $mapped = array_map(static fn (null|string $divisionId): string => (string) $divisionId, self::mappedDivisions($round, $divisionIds));
            $nights[$roundId] ??= ['divisionIds' => [], 'puzzleIds' => array_map(static fn (array $puzzle): string => $puzzle['puzzle_id'], $round['puzzles'])];
            $nights[$roundId]['divisionIds'] = array_values(array_unique([...$nights[$roundId]['divisionIds'], ...$mapped]));
        }

        $hiddenPuzzleIds = [];

        foreach ($hiddenSomewhere as $puzzleId => $hidden) {
            if ($hidden) {
                $hiddenPuzzleIds[(string) $puzzleId] = true;
            }
        }

        $results = [];

        foreach ($cellDrafts as $draft) {
            if ($draft['puzzle'] !== null) {
                $results[] = [(string) $draft['division'], $draft['puzzle']];
            }
        }

        $resolution = LeagueDivisionPuzzles::resolve(
            $divisionKeys,
            array_map(static fn (string $roundId, array $night): LeagueNightPuzzles => new LeagueNightPuzzles($roundId, $night['divisionIds'], $night['puzzleIds']), array_map(strval(...), array_keys($nights)), array_values($nights)),
            $results,
            $structure['division_puzzles'],
            $hiddenPuzzleIds,
        );

        $topTimes = [];

        if ($organiser === false && $structure['show_top_times']) {
            $times = [];

            $skipped = [];

            // Every team of the league ranks (removed teams do not); one the viewer may not see is skipped after ranking
            foreach ($cellDrafts as $draft) {
                if ($draft['puzzle'] === null || isset($removedTeams[$draft['team']])) {
                    continue;
                }

                $times[] = new LeaguePuzzleTime((string) $draft['division'], $draft['puzzle'], $draft['team'], $draft['score'], $nightOrder[$draft['round']] ?? PHP_INT_MAX);

                if ($draft['hidden'] || !isset($viewTeams[$draft['team']])) {
                    $skipped[$draft['team']] = true;
                }
            }

            $topTimes = LeagueDivisionPuzzles::topTimes($times, skipped: $skipped);
        }

        $puzzles = [];

        foreach ($resolution->order as $puzzleId) {
            $imageHidden = $imageHiddenSomewhere[$puzzleId] ?? false;
            $puzzles[$puzzleId] = new LeagueSeasonPuzzle(
                $puzzleId,
                $display[$puzzleId]['name'] ?? '',
                $display[$puzzleId]['pieces'] ?? 0,
                $display[$puzzleId]['brand'] ?? null,
                $imageHidden ? null : $display[$puzzleId]['image'] ?? null,
                $imageHidden,
                $display[$puzzleId]['rounds'] ?? [],
                $imageHidden ? null : $display[$puzzleId]['usual_time'] ?? null,
                $imageHidden ? 0 : $display[$puzzleId]['solved_times'] ?? 0,
            );
        }

        $divisions = [];

        foreach ($divisionKeys as $divisionKey) {
            foreach ($resolution->shownIn($divisionKey) as $puzzleId) {
                $source = $resolution->decisions[$divisionKey][$puzzleId]->source();

                if ($source !== null) {
                    $divisions[$divisionKey][] = new LeagueDivisionPuzzle($puzzleId, $source, $topTimes[$divisionKey][$puzzleId] ?? []);
                }
            }
        }

        return new LeagueSeasonPuzzles(
            showTopTimes: $structure['show_top_times'],
            puzzles: $puzzles,
            divisions: $divisions,
            decisions: $organiser ? $resolution->decisions : [],
            notAssigned: $organiser ? $resolution->notAssigned : [],
        );
    }

    /**
     * Every shown round's entries, normalised: rounds of events the viewer may edit with anything recorded through one
     * GetLeagueRoundEntries statement (unpublished results too), all others through OfficialEntrantsView (published
     * results of public events only - the others are not in $roundsById - with the viewer's blocklist).
     *
     * @param array<string, LeagueStructureRound> $roundsById
     * @param array<string, bool> $asOrganiser
     * @return array<string, list<LeagueEntry>>
     */
    private function entries(array $roundsById, array $asOrganiser, bool $organiser, null|string $viewerPlayerId, bool $asGuest): array
    {
        $entries = [];
        $recorded = [];
        $public = [];

        foreach ($roundsById as $roundId => $round) {
            if ($asOrganiser[strtolower((string) $roundId)] ?? false) {
                if ($round['recorded']) {
                    $recorded[] = (string) $roundId;
                }

                continue;
            }

            if ($round['published'] && $round['public']) {
                $public[$roundId] = RoundCategory::from($round['category']);
            }
        }

        $viewer = $viewerPlayerId !== null ? strtolower($viewerPlayerId) : null;

        foreach ($recorded !== [] ? $this->getLeagueRoundEntries->forRounds($recorded) : [] as $roundId => $roundEntries) {
            $round = $roundsById[$roundId] ?? null;

            if ($round === null) {
                continue;
            }

            foreach ($roundEntries as $entry) {
                $entries[$roundId][] = [
                    'ref' => $entry['ref']->toString(),
                    'participantIds' => array_map(static fn (array $member): string => $member['participantId'], $entry['members']),
                    'result' => $entry['result'],
                    'puzzles' => $entry['puzzles'],
                    'piecesCount' => LeaguePieces::ofEntry($round['puzzle_format'], $round['puzzles_to_solve'], $round['pieces_total'], $round['pieces_by_round_puzzle'], $entry['puzzles']),
                    'missingPieces' => $entry['missingPieces'],
                    'lineUp' => $entry['lineUp'],
                    'hidden' => false,
                    'people' => array_map(static fn (array $member): LeagueViewPerson => self::publicPerson(OfficialEntrantsView::entrant($member['name'], $member['country'], $member['playerId'], $member['playerCode'], null, null, $member['playerIsPrivate'], $viewer, PublicNames::full(''), null, false)), $entry['members']),
                    'eventDivisionId' => $entry['divisionId'],
                ];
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
                    // A league keeps its own scoring (docs/features/online-competitions/extra-time.md): it ranks without
                    // the extra time mark, as the entries above (read from the columns) do
                    'result' => $entry->result->withExtraTime(false),
                    'puzzles' => $entry->puzzles,
                    'piecesCount' => LeaguePieces::ofEntry($round['puzzle_format'], $round['puzzles_to_solve'], $round['pieces_total'], $round['pieces_by_round_puzzle'], $entry->puzzles),
                    'missingPieces' => $entry->missingPieces,
                    'lineUp' => $entry->lineUp,
                    'hidden' => $entry->hiddenFromViewer,
                    'people' => array_map(self::publicPerson(...), $entry->entrants),
                    'eventDivisionId' => $entry->division !== null ? strtolower($entry->division->id) : null,
                ];
            }
        }

        return $entries;
    }

    /**
     * The league divisions a mapping row covers: its own, or every division (null = all; [null] = a league without).
     *
     * @param LeagueStructureRound $round
     * @param list<string> $divisionIds
     * @return list<null|string>
     */
    private static function mappedDivisions(array $round, array $divisionIds): array
    {
        return $round['division_id'] !== null ? [strtolower($round['division_id'])] : ($divisionIds !== [] ? $divisionIds : [null]);
    }

    private static function publicPerson(PublishedRoundEntrant $entrant): LeagueViewPerson
    {
        return new LeagueViewPerson(
            name: $entrant->playerName,
            country: $entrant->playerCountry?->name,
            playerCode: $entrant->playerId !== null ? $entrant->linkedPlayerCode : null,
            linkProfile: $entrant->playerId !== null,
            playerId: $entrant->playerId,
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
     * @param null|string $eventDivision divisions from the event: the league division the entry plays in
     */
    private function noteUnresolved(LeagueEntryResolution $resolution, array $entry, string $weekId, string $roundId, array $teams, array &$warnings, array &$unlinked, null|string $eventDivision = null): void
    {
        match ($resolution->outcome) {
            LeagueEntryResolution::CONFLICT => $warnings[] = new LeagueWarning(LeagueWarningKind::Conflict, weekId: $weekId, roundId: $roundId, participantIds: $entry['participantIds']),
            LeagueEntryResolution::WRONG_DIVISION => $warnings[] = new LeagueWarning(LeagueWarningKind::WrongDivision, weekId: $weekId, entrantId: $resolution->entrantId, roundId: $roundId, participantIds: $entry['participantIds']),
            LeagueEntryResolution::REMOVED_TEAM => $warnings[] = new LeagueWarning(LeagueWarningKind::RemovedTeam, weekId: $weekId, entrantId: $resolution->entrantId, roundId: $roundId),
            LeagueEntryResolution::UNLINKED => $entry['participantIds'] === []
                ? $warnings[] = new LeagueWarning(LeagueWarningKind::TeamWithoutPeople, weekId: $weekId, roundId: $roundId)
                : $unlinked[] = new LeagueUnlinkedEntry($weekId, $roundId, $entry['ref'], $entry['hidden'] ? [] : array_map(static fn (LeagueViewPerson $person): string => $person->name, $entry['people']), $entry['hidden'] ? [] : self::suggestions($entry['people'], $teams), $eventDivision),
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
     * The public view's people of each team from day one (Jan 2026-12: "puzzler names if we have them"): the
     * participants of the league's public events that are the team's own (LeagueIdentity::teamsOf() - an explicit link,
     * the ticket or the same MSP player; a substitute link names nobody), as the event page's public participant list
     * may show them (GetLeagueParticipantEntrants `withPeople`: going, public event, the viewer's blocklist), masked like
     * every person on the table (OfficialEntrantsView::entrant() - a private player is the organiser's name only). The
     * same MSP player (or the same name) once per team, in name order.
     *
     * @param array<string, LeagueParticipantPerson> $people participant id => person
     * @return array<string, list<LeagueViewPerson>> team id => people
     */
    private static function roster(LeagueIdentity $identity, array $people, null|string $viewerPlayerId): array
    {
        $viewer = $viewerPlayerId !== null ? strtolower($viewerPlayerId) : null;
        $roster = [];

        foreach ($people as $participantId => $person) {
            foreach ($identity->teamsOf((string) $participantId) as $team) {
                if ($team['substitute']) {
                    continue;
                }

                $roster[$team['entrantId']][$person->playerId ?? 'name:' . ParticipantNameKey::of($person->name)] ??= self::publicPerson(
                    OfficialEntrantsView::entrant($person->name, $person->country, $person->playerId, $person->playerCode, $person->playerCountry, null, $person->playerIsPrivate, $viewer, $person->names, $person->playerName, $person->isNameHidden),
                );
            }
        }

        return array_map(array_values(...), $roster);
    }

    /**
     * The people of a team = the members of its kept cells, deduplicated (§3.2.9), then (the public view) the team's own
     * people from its events not named yet (roster()).
     *
     * @param array<string, list<LeagueViewPerson>> $peopleOf
     * @param list<LeagueViewPerson> $roster
     * @return list<LeagueViewPerson>
     */
    private static function people(LeagueResult $result, string $entrantId, array $peopleOf, array $roster = []): array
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

        foreach ($roster as $person) {
            $people[$person->name . '|' . $person->playerCode] ??= $person;
        }

        return array_values($people);
    }

    /**
     * The public result: hidden teams' rows dropped after ranking (never renumbered), no puzzles of cells, no warnings -
     * the division tables and the overall alike.
     *
     * @param array<string, LeagueEntrantInput> $entrants
     */
    private static function publicResult(LeagueResult $result, array $entrants): LeagueResult
    {
        $public = static fn (LeagueTable $table): LeagueTable => new LeagueTable(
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
                    array_map(static fn (LeagueWeekCell $cell): LeagueWeekCell => new LeagueWeekCell($cell->status, $cell->value, $cell->dropped, $cell->playedTwice, $cell->withSubstitute, $cell->roundId, null, $cell->makeUpForWeekId, $cell->oneMissing, $cell->divisionId), $row->cells),
                ),
                array_filter($table->rows, static fn (LeagueRow $row): bool => ($entrants[$row->entrantId] ?? null)?->hiddenFromViewer !== true),
            )),
            format: $table->format,
            countedWeekIds: $table->countedWeekIds,
            seasonWeekIds: $table->seasonWeekIds,
        );

        // The overall table (moving-divisions.md Part 3) the same way: hidden rows dropped, no puzzles
        return new LeagueResult(array_map($public, $result->tables), $result->groupTables, $result->awards, overall: $result->overall?->withTable($public($result->overall->table)));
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
