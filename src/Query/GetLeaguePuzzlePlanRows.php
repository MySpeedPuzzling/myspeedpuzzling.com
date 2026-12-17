<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * What the puzzle plan stores and what the nights recorded (docs/features/leagues/puzzle-plan.md), for
 * LeaguePuzzlePlanReader: the organiser's pages, and one team's own puzzle for its player (LeagueTeamPuzzles) - never
 * anything guests share. Ids and puzzle facts only, no names of people.
 *
 * @phpstan-type LeaguePlanEntry array{ref: string, participantIds: list<string>, recorded: bool, didNotStart: bool, roundPuzzleIds: list<string>}
 */
readonly final class GetLeaguePuzzlePlanRows
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The sets in their order, the planned places, and the facts of every puzzle they name (`hidden` / `image` with the
     * site-wide dates applied; a round's own secrecy comes from GetLeagueStructure).
     *
     * @return array{
     *     set: list<array{divisionId: null|string, puzzleId: string, copies: int}>,
     *     planned: array<string, array{puzzleId: string, byHand: bool}>,
     *     puzzles: array<string, array{name: string, pieces: int, brand: null|string, image: null|string, hidden: bool}>,
     * } planned by "team id|round id"
     */
    public function stored(string $leagueId): array
    {
        if (Uuid::isValid($leagueId) === false) {
            return ['set' => [], 'planned' => [], 'puzzles' => []];
        }

        /** @var list<array{kind: string, division_id: null|string, entrant_id: null|string, round_id: null|string, puzzle_id: string, copies: null|int, by_hand: null|bool, name: string, pieces_count: int, brand: null|string, image: null|string, hidden: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT stored.kind, stored.division_id, stored.entrant_id, stored.round_id, stored.puzzle_id, stored.copies, stored.by_hand,
    p.name, p.pieces_count, m.name AS brand,
    CASE WHEN p.hide_image_until > :now::timestamp OR p.hide_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    COALESCE(p.hide_until > :now::timestamp, false) AS hidden
FROM (
    SELECT 'set' AS kind, item.league_division_id AS division_id, NULL::uuid AS entrant_id, NULL::uuid AS round_id, item.puzzle_id, item.copies::int AS copies, NULL::boolean AS by_hand, item.position::int AS position, item.id
    FROM league_puzzle_set_item item
    WHERE item.league_id = :leagueId
    UNION ALL
    SELECT 'planned', NULL, planned.entrant_id, planned.round_id, planned.puzzle_id, NULL, planned.by_hand, NULL, planned.id
    FROM league_planned_puzzle planned
    WHERE planned.league_id = :leagueId
) stored
INNER JOIN puzzle p ON p.id = stored.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
ORDER BY stored.position, stored.id
SQL, [
            'leagueId' => $leagueId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        $set = [];
        $planned = [];
        $puzzles = [];

        foreach ($rows as $row) {
            $puzzleId = strtolower($row['puzzle_id']);
            $puzzles[$puzzleId] ??= ['name' => $row['name'], 'pieces' => $row['pieces_count'], 'brand' => $row['brand'], 'image' => $row['image'], 'hidden' => $row['hidden']];

            if ($row['kind'] === 'set') {
                $set[] = ['divisionId' => $row['division_id'] !== null ? strtolower($row['division_id']) : null, 'puzzleId' => $puzzleId, 'copies' => (int) $row['copies']];
            } else {
                $planned[strtolower($row['entrant_id'] . '|' . $row['round_id'])] = ['puzzleId' => $puzzleId, 'byHand' => $row['by_hand'] === true];
            }
        }

        return ['set' => $set, 'planned' => $planned, 'puzzles' => $puzzles];
    }

    /**
     * Every entry of the league's nights, with a result or without one - which night a team is entered in, and the
     * puzzle it really had.
     *
     * @return array<string, list<LeaguePlanEntry>> by round id
     */
    public function entries(string $leagueId): array
    {
        if (Uuid::isValid($leagueId) === false) {
            return [];
        }

        return $this->entriesOf(
            'SELECT DISTINCT lwr.round_id FROM league_week_round lwr INNER JOIN league_week w ON w.id = lwr.week_id WHERE w.league_id = :leagueId',
            ['leagueId' => $leagueId],
        );
    }

    /**
     * The planned places of rounds where each entry solves one of the round's puzzles - the round puzzle planned, and
     * the divisions the night is for. A planned puzzle the round does not hold is no plan for it, and neither is a row
     * left on a night that only makes up for others by now. Those make-up nights of a league with a plan come along in
     * the same statement (makeUpNights() has their facts), so a round of no league never costs more than this one.
     *
     * @param list<string> $roundIds
     * @return array{
     *     planned: list<array{leagueId: string, entrantId: string, roundId: string, roundPuzzleId: string, divisionIds: list<string>}>,
     *     makeUps: array<string, list<string>>,
     * } makeUps = league id => its make-up nights among the rounds
     */
    public function plannedInRounds(array $roundIds): array
    {
        if ($roundIds === []) {
            return ['planned' => [], 'makeUps' => []];
        }

        /** @var list<array{league_id: string, entrant_id: null|string, round_id: string, round_puzzle_id: null|string, divisions: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT planned.league_id, planned.entrant_id, planned.round_id, crp.id AS round_puzzle_id,
    (
        SELECT string_agg(DISTINCT division.id::text, ',')
        FROM league_week_round lwr
        INNER JOIN league_week w ON w.id = lwr.week_id AND w.league_id = planned.league_id
        INNER JOIN league_division division ON division.league_id = planned.league_id AND division.id = COALESCE(lwr.league_division_id, division.id)
        WHERE lwr.round_id = planned.round_id
    ) AS divisions,
    planned.id
FROM league_planned_puzzle planned
INNER JOIN competition_round cr ON cr.id = planned.round_id AND cr.puzzle_format = 'pick' AND cr.puzzles_to_solve = 1
INNER JOIN competition_round_puzzle crp ON crp.round_id = planned.round_id AND crp.puzzle_id = planned.puzzle_id
WHERE planned.round_id IN (:roundIds)
    AND COALESCE((
        SELECT bool_and(lwr.make_up)
        FROM league_week_round lwr
        INNER JOIN league_week w ON w.id = lwr.week_id AND w.league_id = planned.league_id
        WHERE lwr.round_id = planned.round_id
    ), false) = false
UNION ALL
SELECT DISTINCT w.league_id, NULL::uuid, lwr.round_id, NULL::uuid, NULL::text, NULL::uuid
FROM league_week_round lwr
INNER JOIN league_week w ON w.id = lwr.week_id
INNER JOIN competition_round cr ON cr.id = lwr.round_id AND cr.puzzle_format = 'pick' AND cr.puzzles_to_solve = 1
WHERE lwr.round_id IN (:roundIds)
    AND lwr.make_up
    AND EXISTS (SELECT 1 FROM league_planned_puzzle planned WHERE planned.league_id = w.league_id)
ORDER BY id, league_id, round_id
SQL, ['roundIds' => $roundIds], ['roundIds' => ArrayParameterType::STRING]);

        $planned = [];
        $makeUps = [];

        foreach ($rows as $row) {
            $leagueId = strtolower($row['league_id']);
            $roundId = strtolower($row['round_id']);

            if ($row['entrant_id'] === null || $row['round_puzzle_id'] === null) {
                $makeUps[$leagueId][] = $roundId;

                continue;
            }

            $planned[] = [
                'leagueId' => $leagueId,
                'entrantId' => strtolower($row['entrant_id']),
                'roundId' => $roundId,
                'roundPuzzleId' => strtolower($row['round_puzzle_id']),
                'divisionIds' => $row['divisions'] !== null ? explode(',', strtolower($row['divisions'])) : [],
            ];
        }

        return ['planned' => $planned, 'makeUps' => $makeUps];
    }

    /**
     * What tells which puzzle a team missed: every night of the league per week and division (a night for every division
     * is one per division; null = a league without divisions), the planned puzzles, and what the make-up nights hold.
     *
     * @param list<string> $makeUpRoundIds
     * @return array{
     *     nights: list<array{roundId: string, weekId: string, divisionId: null|string, makeUp: bool}>,
     *     planned: array<string, string>,
     *     roundPuzzles: array<string, array<string, string>>,
     * } planned = "team id|round id" => puzzle id; roundPuzzles = make-up night => puzzle id => round puzzle id
     */
    public function makeUpNights(string $leagueId, array $makeUpRoundIds): array
    {
        /** @var list<array{kind: string, round_id: string, a: string, b: null|string, make_up: null|bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT 'night' AS kind, lwr.round_id, lwr.week_id AS a, division.id AS b, lwr.make_up
FROM league_week_round lwr
INNER JOIN league_week w ON w.id = lwr.week_id
LEFT JOIN league_division division ON division.league_id = w.league_id AND division.id = COALESCE(lwr.league_division_id, division.id)
WHERE w.league_id = :leagueId
UNION ALL
SELECT 'planned', planned.round_id, planned.entrant_id, planned.puzzle_id, NULL
FROM league_planned_puzzle planned
WHERE planned.league_id = :leagueId
UNION ALL
SELECT 'round_puzzle', crp.round_id, crp.puzzle_id, crp.id, NULL
FROM competition_round_puzzle crp
WHERE crp.round_id IN (:roundIds)
ORDER BY 1, 2, 3, 4
SQL, ['leagueId' => $leagueId, 'roundIds' => $makeUpRoundIds], ['roundIds' => ArrayParameterType::STRING]);

        $nights = [];
        $planned = [];
        $roundPuzzles = [];

        foreach ($rows as $row) {
            $roundId = strtolower($row['round_id']);
            $a = strtolower($row['a']);
            $b = $row['b'] !== null ? strtolower($row['b']) : null;

            if ($row['kind'] === 'night') {
                $nights[] = ['roundId' => $roundId, 'weekId' => $a, 'divisionId' => $b, 'makeUp' => $row['make_up'] === true];
            } elseif ($b !== null && $row['kind'] === 'planned') {
                $planned[$a . '|' . $roundId] = $b;
            } elseif ($b !== null) {
                $roundPuzzles[$roundId][$a] = $b;
            }
        }

        return ['nights' => $nights, 'planned' => $planned, 'roundPuzzles' => $roundPuzzles];
    }

    /**
     * entries() of these rounds only.
     *
     * @param list<string> $roundIds
     * @return array<string, list<LeaguePlanEntry>> by round id
     */
    public function entriesOfRounds(array $roundIds): array
    {
        return $roundIds === [] ? [] : $this->entriesOf('SELECT id AS round_id FROM competition_round WHERE id IN (:roundIds)', ['roundIds' => $roundIds]);
    }

    /**
     * @param array<string, string|list<string>> $parameters
     * @return array<string, list<LeaguePlanEntry>>
     */
    private function entriesOf(string $rounds, array $parameters): array
    {
        $going = CompetitionParticipantGoing::sql('cp');

        /** @var list<array{kind: string, round_id: string, id: string, recorded: bool, result_did_not_start: bool, result_puzzles: null|string, participants: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
WITH night AS (
    {$rounds}
)
SELECT 'participant_round' AS kind, cpr.round_id, cpr.id, cpr.result_entered_at IS NOT NULL AS recorded, cpr.result_did_not_start, cpr.result_puzzles::text AS result_puzzles, cp.id::text AS participants
FROM competition_participant_round cpr
INNER JOIN night ON night.round_id = cpr.round_id
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id AND {$going}
WHERE cpr.team_id IS NULL
UNION ALL
SELECT 'team', ct.round_id, ct.id, ct.result_entered_at IS NOT NULL, ct.result_did_not_start, ct.result_puzzles::text,
    (
        SELECT string_agg(cp.id::text, ',' ORDER BY cp.id)
        FROM competition_participant_round m
        INNER JOIN competition_participant cp ON cp.id = m.participant_id AND {$going}
        WHERE m.team_id = ct.id
    )
FROM competition_team ct
INNER JOIN night ON night.round_id = ct.round_id
ORDER BY 2, 1, 3
SQL, $parameters, array_map(static fn (string|array $value): ArrayParameterType|ParameterType => is_array($value) ? ArrayParameterType::STRING : ParameterType::STRING, $parameters));

        $entries = [];

        foreach ($rows as $row) {
            $ref = $row['kind'] === 'team' ? RoundEntryRef::team($row['id']) : RoundEntryRef::participantRound($row['id']);
            $entries[strtolower($row['round_id'])][] = [
                'ref' => $ref->toString(),
                'participantIds' => $row['participants'] !== null && $row['participants'] !== '' ? explode(',', strtolower($row['participants'])) : [],
                'recorded' => $row['recorded'],
                'didNotStart' => $row['result_did_not_start'],
                'roundPuzzleIds' => RoundEntryPuzzles::fromStored($row['result_puzzles'])?->roundPuzzleIds() ?? [],
            ];
        }

        return $entries;
    }
}
