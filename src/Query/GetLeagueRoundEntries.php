<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\RoundEntryLineUp;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * The recorded entries of many rounds in one statement - LeagueReader's organiser read of the rounds whose event the
 * viewer may COMPETITION_EDIT (unpublished results too, like GetRoundResultEntries, which reads one round in 3-4
 * statements). Only entries with a result entered; people and teams of going participants (CompetitionParticipantGoing),
 * members of a pair/team in name order. The round's own facts (pieces, limit) come from GetLeagueStructure.
 *
 * Organiser tooling behind COMPETITION_EDIT: no blocklist; private players come with their raw `is_private` flag and
 * are masked by the reader (OfficialEntrantsView::entrant()).
 *
 * `divisionId` = the entry's event division, only when the round uses it (as OfficialEntrantsView reads it - a division
 * the round does not use is none) - the league's divisions from the event (moving-divisions.md Part 1).
 *
 * @phpstan-type LeagueRoundEntryMember array{participantId: string, name: string, country: null|string, playerId: null|string, playerCode: null|string, playerIsPrivate: bool}
 * @phpstan-type LeagueRoundEntry array{ref: RoundEntryRef, result: RoundEntryResult, puzzles: null|RoundEntryPuzzles, missingPieces: null|int, lineUp: null|RoundEntryLineUp, members: list<LeagueRoundEntryMember>, divisionId: null|string}
 */
readonly final class GetLeagueRoundEntries
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $roundIds
     * @return array<string, list<LeagueRoundEntry>> round id (lower case) => its recorded entries
     */
    public function forRounds(array $roundIds): array
    {
        $roundIds = array_values(array_unique(array_filter(array_map(strtolower(...), $roundIds), Uuid::isValid(...))));

        if ($roundIds === []) {
            return [];
        }

        $going = CompetitionParticipantGoing::sql('cp');
        $division = static fn (string $alias): string => "CASE WHEN EXISTS (SELECT 1 FROM competition_round_division crd WHERE crd.round_id = {$alias}.round_id AND crd.division_id = {$alias}.division_id) THEN {$alias}.division_id END";
        $cprDivision = $division('cpr');
        $ctDivision = $division('ct');
        $member = "json_build_object('participantId', cp.id, 'name', cp.name, 'country', cp.country, 'playerId', p.id, 'playerCode', p.code, 'playerIsPrivate', COALESCE(p.is_private, false))";

        /** @var list<array{kind: string, round_id: string, id: string, result_seconds: null|int, result_pieces_placed: null|int, result_did_not_start: bool, result_missing_pieces: null|int, result_line_up: null|string, result_puzzles: null|string, members: null|string, division_id: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT 'participant_round' AS kind, cpr.round_id, cpr.id, cpr.result_seconds, cpr.result_pieces_placed, cpr.result_did_not_start, cpr.result_missing_pieces, NULL AS result_line_up, cpr.result_puzzles::text AS result_puzzles,
    json_build_array({$member})::text AS members,
    {$cprDivision} AS division_id
FROM competition_participant_round cpr
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id AND {$going}
LEFT JOIN player p ON p.id = cp.player_id
WHERE cpr.round_id IN (:roundIds)
    AND cpr.team_id IS NULL
    AND cpr.result_entered_at IS NOT NULL
UNION ALL
SELECT 'team', ct.round_id, ct.id, ct.result_seconds, ct.result_pieces_placed, ct.result_did_not_start, ct.result_missing_pieces, ct.result_line_up, ct.result_puzzles::text,
    (
        SELECT json_agg({$member} ORDER BY cp.name, cp.id)::text
        FROM competition_participant_round m
        INNER JOIN competition_participant cp ON cp.id = m.participant_id AND {$going}
        LEFT JOIN player p ON p.id = cp.player_id
        WHERE m.team_id = ct.id
    ),
    {$ctDivision}
FROM competition_team ct
WHERE ct.round_id IN (:roundIds)
    AND ct.result_entered_at IS NOT NULL
ORDER BY 2, 1, 3
SQL, [
            'roundIds' => $roundIds,
        ], [
            'roundIds' => ArrayParameterType::STRING,
        ]);

        $entries = [];

        foreach ($rows as $row) {
            $entries[strtolower($row['round_id'])][] = [
                'ref' => $row['kind'] === 'team' ? RoundEntryRef::team($row['id']) : RoundEntryRef::participantRound($row['id']),
                'result' => RoundEntryResult::fromColumns($row['result_seconds'], $row['result_pieces_placed'], $row['result_did_not_start']),
                'puzzles' => RoundEntryPuzzles::fromStored($row['result_puzzles']),
                'missingPieces' => $row['result_missing_pieces'],
                'lineUp' => $row['result_line_up'] !== null ? RoundEntryLineUp::tryFrom($row['result_line_up']) : null,
                'members' => self::members($row['members']),
                'divisionId' => $row['division_id'] !== null ? strtolower($row['division_id']) : null,
            ];
        }

        return $entries;
    }

    /**
     * @return list<LeagueRoundEntryMember>
     */
    private static function members(null|string $json): array
    {
        $items = $json !== null ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : [];
        $members = [];

        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_array($item) || !is_string($item['participantId'] ?? null) || !is_string($item['name'] ?? null)) {
                continue;
            }

            $members[] = [
                'participantId' => strtolower($item['participantId']),
                'name' => $item['name'],
                'country' => is_string($item['country'] ?? null) ? $item['country'] : null,
                'playerId' => is_string($item['playerId'] ?? null) ? strtolower($item['playerId']) : null,
                'playerCode' => is_string($item['playerCode'] ?? null) ? $item['playerCode'] : null,
                'playerIsPrivate' => ($item['playerIsPrivate'] ?? false) === true,
            ];
        }

        return $members;
    }
}
