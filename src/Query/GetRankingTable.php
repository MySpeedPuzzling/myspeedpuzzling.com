<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\League\Ranking\RankingLineInput;
use SpeedPuzzling\Web\Results\League\Ranking\RankingLineView;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;

/**
 * The people of a ranking over time with their lines of points, in one statement whatever its size
 * (docs/features/leagues/ranking.md). Only lines that may be seen now: of a round that still counts (GetRankingRounds -
 * published, of a public event of the home, not left out) whose participant is still on the list, and those of a list whose
 * names the organiser may show - `$asOrganiser` = of every list. Raw: whom this viewer may see, and under which name, is RankingReader's - never read it directly.
 *
 * @phpstan-type Person array{personId: string, name: string, shownName: null|string, country: null|string, playerId: null|string, playerIsPrivate: bool, nameHidden: bool, shorteningEvents: list<string>, lines: list<RankingLineInput>}
 */
readonly final class GetRankingTable
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @param bool $asGuest the raw private setting, whoever is signed in (the guests' shared answers)
     *
     * @return list<Person> by person id - the order they came to the ranking
     */
    public function people(string $leagueId, bool $asOrganiser, bool $asGuest = false): array
    {
        $isPrivate = $asGuest ? 'pl.is_private' : $this->privateProfileAccess->sqlIsPrivate('pl');
        $rounds = self::sqlRounds();
        $nameHidden = GetPublicParticipantNames::sqlIsHidden('cp');

        /** @var list<array{id: string, name: string, name_hidden: null|bool, shown_name: null|string, country: null|string, player_id: null|string, player_country: null|string, player_is_private: null|bool, shortening: null|string, lines: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
WITH rounds AS MATERIALIZED ({$rounds})
SELECT rp.id, rp.name, bool_or({$nameHidden}) AS name_hidden, rp.shown_name, pl.id AS player_id, pl.country AS player_country, {$isPrivate} AS player_is_private,
    (array_agg(COALESCE(pt.country, cp.country) ORDER BY pt.day DESC, pt.id DESC) FILTER (WHERE COALESCE(pt.country, cp.country) IS NOT NULL))[1] AS country,
    json_agg(DISTINCT r.competition_id) FILTER (WHERE r.shortens) AS shortening,
    json_agg(json_build_array(pt.id, pt.day, pt.points, pt.events, COALESCE(r.count_key, ''), pt.double_key, pt.double_rank, pt.import_id IS NOT NULL) ORDER BY pt.day DESC, pt.id DESC) AS lines
FROM league_ranking_point pt
INNER JOIN league_ranking_person rp ON rp.id = pt.person_id
LEFT JOIN rounds r ON r.id = pt.round_id
LEFT JOIN league_ranking_import i ON i.id = pt.import_id
LEFT JOIN competition_participant_round e ON e.id = pt.entry_id
LEFT JOIN competition_participant cp ON cp.id = e.participant_id
LEFT JOIN player pl ON pl.id = rp.player_id
WHERE pt.league_id = :leagueId
    AND ((r.id IS NOT NULL AND cp.deleted_at IS NULL) OR (pt.import_id IS NOT NULL AND (i.names_public_at IS NOT NULL OR CAST(:asOrganiser AS boolean))))
GROUP BY rp.id, pl.id
ORDER BY rp.id
SQL, ['leagueId' => $leagueId, 'asOrganiser' => $asOrganiser ? 'true' : 'false']);

        $people = [];

        foreach ($rows as $row) {
            /** @var list<array{string, string, int, int, string, null|string, int, bool}> $lines */
            $lines = json_decode($row['lines'], true, flags: JSON_THROW_ON_ERROR);
            /** @var list<string> $shortening */
            $shortening = $row['shortening'] !== null ? json_decode($row['shortening'], true, flags: JSON_THROW_ON_ERROR) : [];
            $private = $row['player_is_private'] === true;
            // Hidden by the organisers of one of their events (hidden-names.md): nobody but the organiser learns whose line it is
            $isHidden = $asOrganiser === false && $row['name_hidden'] === true;
            $people[] = [
                'personId' => strtolower($row['id']),
                'name' => $isHidden ? '' : $row['name'],
                'nameHidden' => $isHidden,
                'shownName' => $isHidden ? null : $row['shown_name'],
                // The organiser's word first; the profile's only of somebody who shows it to everybody
                'country' => $isHidden ? null : CountryCode::fromCode($row['country'] ?? ($private ? null : $row['player_country']))?->name,
                'playerId' => $row['player_id'] !== null && $isHidden === false ? strtolower($row['player_id']) : null,
                'playerIsPrivate' => $private,
                'shorteningEvents' => array_map(strtolower(...), $shortening),
                'lines' => array_map(static fn (array $line): RankingLineInput => new RankingLineInput(...$line), $lines),
            ];
        }

        return $people;
    }

    /**
     * The lines of one person, the newest first, with what each was for.
     *
     * @return list<RankingLineView>
     */
    public function linesOf(string $leagueId, string $personId, bool $asOrganiser): array
    {
        $rounds = self::sqlRounds();

        /** @var list<array{id: string, day: string, points: int, events: int, place: null|int, field_size: null|int, unfinished: bool, event_name: string, round_name: null|string, note: null|string, imported: bool, event_key: string, double_key: null|string, double_rank: int, event_slug: null|string, series_slug: null|string, round_slug: null|string, matched_by: null|string, name: string, solved_offline: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
WITH rounds AS MATERIALIZED ({$rounds})
SELECT pt.id, pt.day, pt.points, pt.events, pt.place, pt.field_size, pt.unfinished, COALESCE(c.name, pt.event_name, '') AS event_name, cr.name AS round_name, pt.note,
    pt.import_id IS NOT NULL AS imported, COALESCE(r.count_key, '') AS event_key, pt.double_key, pt.double_rank, c.slug AS event_slug, cs.slug AS series_slug, cr.slug AS round_slug, pt.matched_by, pt.name,
    e.result_solved_offline_at IS NOT NULL AS solved_offline
FROM league_ranking_point pt
LEFT JOIN rounds r ON r.id = pt.round_id
LEFT JOIN league_ranking_import i ON i.id = pt.import_id
LEFT JOIN competition_round cr ON cr.id = r.id
LEFT JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN competition_participant_round e ON e.id = pt.entry_id
LEFT JOIN competition_participant cp ON cp.id = e.participant_id
WHERE pt.league_id = :leagueId AND pt.person_id = :personId
    AND ((r.id IS NOT NULL AND cp.deleted_at IS NULL) OR (pt.import_id IS NOT NULL AND (i.names_public_at IS NOT NULL OR CAST(:asOrganiser AS boolean))))
ORDER BY pt.day DESC, pt.id DESC
SQL, ['leagueId' => $leagueId, 'personId' => $personId, 'asOrganiser' => $asOrganiser ? 'true' : 'false']);

        return array_map(static fn (array $row): RankingLineView => new RankingLineView(
            strtolower($row['id']),
            $row['day'],
            $row['points'],
            $row['events'],
            $row['place'],
            $row['field_size'],
            $row['unfinished'],
            $row['event_name'],
            $row['round_name'],
            $row['note'],
            $row['imported'],
            $row['event_slug'],
            $row['series_slug'],
            $row['round_slug'],
            $row['matched_by'] !== null ? RankingMatch::from($row['matched_by']) : null,
            $row['name'],
            new RankingLineInput(strtolower($row['id']), $row['day'], $row['points'], $row['events'], $row['event_key'], $row['double_key'], $row['double_rank'], $row['imported']),
            solvedOffline: $row['solved_offline'],
        ), $rows);
    }

    /**
     * The ranking's rounds that count now (`:leagueId`); a line's event key is its round's count key
     * (GetRankingRounds::sqlCountKey() - the event and the round's puzzles, RankingEventCounts::Once).
     */
    private static function sqlRounds(): string
    {
        $inRanking = GetRankingRounds::sqlInRanking();
        $leftOut = GetRankingRounds::sqlLeftOut();
        $namesShown = GetPublicParticipantNames::sqlColumn('c');
        $countKey = GetRankingRounds::sqlCountKey();

        return <<<SQL
SELECT cr.id, c.id AS competition_id, {$namesShown} IS NOT NULL AS shortens, {$countKey} AS count_key
    FROM (SELECT DISTINCT round_id FROM league_ranking_point WHERE league_id = :leagueId AND round_id IS NOT NULL) ranked
    INNER JOIN league l ON l.id = :leagueId
    INNER JOIN competition_round cr ON cr.id = ranked.round_id
    INNER JOIN competition c ON c.id = cr.competition_id
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    WHERE {$inRanking} AND NOT {$leftOut}
SQL;
    }
}
