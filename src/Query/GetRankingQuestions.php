<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\League\Ranking\RankingCandidate;
use SpeedPuzzling\Web\Results\League\Ranking\RankingQuestion;
use SpeedPuzzling\Web\Results\League\Ranking\RankingReview;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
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
        /** @var list<array{id: string, name: string, name_key: string, event_name: string, competition_id: null|string, day: string, place: null|int, field_size: null|int, country: null|string, waits_because: string, likely: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT pt.id, pt.name, pt.name_key, COALESCE(c.name, pt.event_name, '') AS event_name, cr.competition_id, pt.day, pt.place, pt.field_size, COALESCE(pt.country, cp.country) AS country,
    pt.waits_because, pt.likely_person_id AS likely
FROM league_ranking_point pt
LEFT JOIN competition_round cr ON cr.id = pt.round_id
LEFT JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_participant_round e ON e.id = pt.entry_id
LEFT JOIN competition_participant cp ON cp.id = e.participant_id
WHERE pt.league_id = :leagueId AND pt.person_id IS NULL
ORDER BY pt.name_key, pt.day, pt.id
SQL, ['leagueId' => $leagueId]);

        if ($rows === []) {
            return [];
        }

        $people = $this->people($leagueId, <<<SQL
person_id IN (
    SELECT known.person_id FROM league_ranking_point known
    INNER JOIN league_ranking_point waits ON waits.league_id = known.league_id AND waits.person_id IS NULL AND waits.name_key = known.name_key
    WHERE known.league_id = :leagueId AND known.person_id IS NOT NULL
    UNION ALL
    SELECT likely_person_id FROM league_ranking_point WHERE league_id = :leagueId AND person_id IS NULL AND likely_person_id IS NOT NULL
)
SQL);

        return array_map(static function (array $row) use ($people): RankingQuestion {
            $likely = $row['likely'] !== null ? strtolower($row['likely']) : null;
            $event = self::eventKey($row['competition_id'], $row['event_name'], $row['day']);
            // Nobody was at one event as two people
            $candidates = array_values(array_filter($people, static fn (RankingCandidate $person): bool => !isset($person->eventKeys[$event]) && ($person->personId === $likely || isset($person->nameKeys[$row['name_key']]))));
            $country = $row['country'] !== null ? strtolower($row['country']) : null;
            $fromThere = array_filter($candidates, static fn (RankingCandidate $person): bool => $country !== null && $person->country === $country);
            // Said only when it tells them apart: not for two people who are alike in everything we know
            $mostLikely = count($candidates) > 1 && count($fromThere) === 1 ? array_values($fromThere)[0] : null;
            usort($candidates, static fn (RankingCandidate $a, RankingCandidate $b): int => [$b === $mostLikely, $b->personId === $likely, count($b->events)] <=> [$a === $mostLikely, $a->personId === $likely, count($a->events)] ?: strcmp($a->personId, $b->personId));

            return new RankingQuestion(
                strtolower($row['id']),
                $row['name'],
                $row['event_name'],
                $row['day'],
                $row['place'],
                $row['field_size'],
                $country,
                RankingWait::from($row['waits_because']),
                $candidates,
                $mostLikely?->personId,
            );
        }, $rows);
    }

    /**
     * Two people who are in the ranking and may be one: a line of the first says so (LeagueRankingPoint::maybeAlso()).
     *
     * @return list<array{RankingCandidate, RankingCandidate}>
     */
    public function pairs(string $leagueId): array
    {
        /** @var list<array{person: string, other: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT DISTINCT person_id AS person, likely_person_id AS other FROM league_ranking_point WHERE league_id = :leagueId AND person_id IS NOT NULL AND likely_person_id IS NOT NULL ORDER BY 1, 2',
            ['leagueId' => $leagueId],
        );

        if ($rows === []) {
            return [];
        }

        $people = $this->people($leagueId, <<<SQL
person_id IN (
    SELECT unnest(ARRAY[person_id, likely_person_id]) FROM league_ranking_point WHERE league_id = :leagueId AND person_id IS NOT NULL AND likely_person_id IS NOT NULL
)
SQL);
        $pairs = [];

        foreach ($rows as $row) {
            $person = $people[strtolower($row['person'])] ?? null;
            $other = $people[strtolower($row['other'])] ?? null;

            if ($person !== null && $other !== null && !isset($pairs[$other->personId . $person->personId])) {
                $pairs[$person->personId . $other->personId] = [$person, $other];
            }
        }

        return array_values($pairs);
    }

    /**
     * @param string $which a condition over `person_id`
     *
     * @return array<string, RankingCandidate>
     */
    private function people(string $leagueId, string $which): array
    {
        /** @var list<array{person_id: string, name_key: string, event_name: string, competition_id: null|string, day: string, country: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT pt.person_id, pt.name_key, COALESCE(c.name, pt.event_name, '') AS event_name, cr.competition_id, pt.day, COALESCE(pt.country, cp.country) AS country
FROM league_ranking_point pt
LEFT JOIN competition_round cr ON cr.id = pt.round_id
LEFT JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_participant_round e ON e.id = pt.entry_id
LEFT JOIN competition_participant cp ON cp.id = e.participant_id
WHERE pt.league_id = :leagueId AND pt.{$which}
ORDER BY pt.day DESC, pt.id DESC
SQL, ['leagueId' => $leagueId]);
        $of = [];

        foreach ($rows as $row) {
            $personId = strtolower($row['person_id']);
            $eventKey = self::eventKey($row['competition_id'], $row['event_name'], $row['day']);
            $of[$personId]['country'] ??= $row['country'] !== null ? strtolower($row['country']) : null;
            $of[$personId]['names'][$row['name_key']] = true;
            $of[$personId]['events'][$eventKey] = ['name' => $row['event_name'], 'day' => $row['day']];
        }

        $people = [];

        foreach ($of as $personId => $person) {
            $people[$personId] = new RankingCandidate($personId, $person['country'], array_values($person['events']), array_map(static fn (): bool => true, $person['events']), $person['names']);
        }

        return $people;
    }

    private static function eventKey(null|string $competitionId, string $eventName, string $day): string
    {
        return $competitionId !== null ? strtolower($competitionId) : RankingImportedLine::eventKeyOf($eventName, $day);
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
