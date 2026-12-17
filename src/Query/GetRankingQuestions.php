<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\League\Ranking\RankingQuestion;
use SpeedPuzzling\Web\Results\League\Ranking\RankingReview;
use SpeedPuzzling\Web\Value\League\Ranking\RankingWait;

/**
 * What the organiser is asked on "Who is who?" of a ranking over time (docs/features/leagues/ranking.md "Who is who"). Only
 * what the organiser's own lists say - never an account, an e-mail or a ticket.
 */
readonly final class GetRankingQuestions
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<RankingQuestion> people of one name together, the oldest event first
     */
    public function of(string $leagueId): array
    {
        /** @var list<array{id: string, name: string, event_name: string, day: string, place: null|int, field_size: null|int, country: null|string, waits_because: string, candidates: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
WITH named AS (
    SELECT pt.person_id, rp.name, rp.shown_name, COUNT(*) AS events,
        (array_agg(COALESCE(c.name, pt.event_name) ORDER BY pt.day DESC, pt.id DESC))[1] AS last_event,
        MAX(pt.day) AS last_day,
        (array_agg(COALESCE(pt.country, cp.country) ORDER BY pt.day DESC, pt.id DESC) FILTER (WHERE COALESCE(pt.country, cp.country) IS NOT NULL))[1] AS country,
        array_agg(DISTINCT pt.name_key) AS name_keys
    FROM league_ranking_point pt
    INNER JOIN league_ranking_person rp ON rp.id = pt.person_id
    LEFT JOIN competition_round cr ON cr.id = pt.round_id
    LEFT JOIN competition c ON c.id = cr.competition_id
    LEFT JOIN competition_participant_round e ON e.id = pt.entry_id
    LEFT JOIN competition_participant cp ON cp.id = e.participant_id
    WHERE pt.league_id = :leagueId
    GROUP BY pt.person_id, rp.name, rp.shown_name
)
SELECT pt.id, pt.name, COALESCE(c.name, pt.event_name, '') AS event_name, pt.day, pt.place, pt.field_size, COALESCE(pt.country, cp.country) AS country, pt.waits_because,
    (
        SELECT json_agg(json_build_object('id', n.person_id, 'name', COALESCE(n.shown_name, n.name), 'events', n.events, 'lastEvent', COALESCE(n.last_event, ''), 'lastDay', n.last_day, 'country', n.country)
            ORDER BY (n.person_id = pt.likely_person_id) IS TRUE DESC, n.events DESC, n.person_id)
        FROM named n
        WHERE pt.name_key = ANY(n.name_keys) OR n.person_id = pt.likely_person_id
    ) AS candidates
FROM league_ranking_point pt
LEFT JOIN competition_round cr ON cr.id = pt.round_id
LEFT JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_participant_round e ON e.id = pt.entry_id
LEFT JOIN competition_participant cp ON cp.id = e.participant_id
WHERE pt.league_id = :leagueId AND pt.person_id IS NULL
ORDER BY pt.name_key, pt.day, pt.id
SQL, ['leagueId' => $leagueId]);

        return array_map(static function (array $row): RankingQuestion {
            /** @var list<array{id: string, name: string, events: int, lastEvent: string, lastDay: string, country: null|string}> $candidates */
            $candidates = $row['candidates'] !== null ? json_decode($row['candidates'], true, flags: JSON_THROW_ON_ERROR) : [];

            return new RankingQuestion(
                strtolower($row['id']),
                $row['name'],
                $row['event_name'],
                $row['day'],
                $row['place'],
                $row['field_size'],
                $row['country'],
                RankingWait::from($row['waits_because']),
                $candidates,
            );
        }, $rows);
    }

    /**
     * @return list<RankingReview>
     */
    public function toReview(string $leagueId): array
    {
        /** @var list<array{id: string, name: string, events: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT rp.id, COALESCE(rp.shown_name, rp.name) AS name, json_agg(json_build_array(COALESCE(c.name, pt.event_name, ''), pt.day) ORDER BY pt.day, pt.id) AS events
FROM league_ranking_point pt
INNER JOIN league_ranking_person rp ON rp.id = pt.person_id
LEFT JOIN competition_round cr ON cr.id = pt.round_id
LEFT JOIN competition c ON c.id = cr.competition_id
WHERE pt.league_id = :leagueId AND EXISTS (
    SELECT 1 FROM league_ranking_point own
    INNER JOIN league_ranking_shared_name sn ON sn.league_id = own.league_id AND sn.name_key = own.name_key
    WHERE own.league_id = :leagueId AND own.person_id = pt.person_id AND own.matched_by = 'name'
)
GROUP BY rp.id
ORDER BY LOWER(rp.name), rp.id
SQL, ['leagueId' => $leagueId]);

        return array_map(static function (array $row): RankingReview {
            /** @var list<array{string, string}> $events */
            $events = json_decode($row['events'], true, flags: JSON_THROW_ON_ERROR);

            return new RankingReview(strtolower($row['id']), $row['name'], array_map(static fn (array $event): array => ['name' => $event[0], 'day' => $event[1]], $events));
        }, $rows);
    }
}
