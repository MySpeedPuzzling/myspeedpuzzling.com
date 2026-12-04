<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\CompetitionStandingsPresent;

/**
 * Does a published standing (or a published league - leagues PUB) count a round - and is the round published? (A `stages` standing, competition toolkit v2
 * S5, counts every round of its category - its bracket's rounds are read from the steps at compute time, a round of the
 * category outside the bracket only costs a needless new generation.) Does an event have a published standing?
 * One statement each (competition toolkit v2 S1, displays-standings.md §2.2). Read through CompetitionStandingsPresence,
 * which keeps the answer, never directly from a write path.
 */
readonly final class GetCompetitionStandingsPresence
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function ofRound(string $roundId): CompetitionStandingsPresent
    {
        if (Uuid::isValid($roundId) === false) {
            return CompetitionStandingsPresent::none(null);
        }

        /** @var false|array{competition_id: string, round_published: bool, in_published_standing: bool, any_published: bool} $row */
        $row = $this->database->executeQuery(
            <<<SQL
SELECT
    r.competition_id,
    r.results_published_at IS NOT NULL AS round_published,
    EXISTS (
        SELECT 1 FROM competition_standing s
        WHERE s.competition_id = r.competition_id AND s.published_at IS NOT NULL
            -- a `stages` standing (v2 S5) keeps no round list: its rounds are the bracket's of its category
            AND (s.round_ids @> to_jsonb(lower(r.id::text)) OR (s.mode = 'stages' AND s.category = r.category))
    -- a round of a published league counts too (leagues PUB, plan-review #2 option (c)): only this per-round statement
    -- reads it - the event-level ones stay without competition_round (CompetitionDisplayLiveUpdatesTest)
    ) OR EXISTS (
        SELECT 1 FROM league_week_round lwr
        INNER JOIN league_week lw ON lw.id = lwr.week_id
        INNER JOIN league l ON l.id = lw.league_id
        WHERE lwr.round_id = r.id AND l.published_at IS NOT NULL
    ) AS in_published_standing,
    EXISTS (SELECT 1 FROM competition_standing s WHERE s.competition_id = r.competition_id AND s.published_at IS NOT NULL) AS any_published
FROM competition_round r
WHERE r.id = :roundId
SQL,
            ['roundId' => $roundId],
        )->fetchAssociative();

        if ($row === false) {
            return CompetitionStandingsPresent::none(null);
        }

        return new CompetitionStandingsPresent(strtolower($row['competition_id']), (bool) $row['in_published_standing'], (bool) $row['round_published'], (bool) $row['any_published']);
    }

    public function ofCompetition(string $competitionId): CompetitionStandingsPresent
    {
        if (Uuid::isValid($competitionId) === false) {
            return CompetitionStandingsPresent::none(null);
        }

        $any = $this->database->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM competition_standing s WHERE s.competition_id = :competitionId AND s.published_at IS NOT NULL)',
            ['competitionId' => $competitionId],
        );

        return new CompetitionStandingsPresent(strtolower($competitionId), false, false, (bool) $any);
    }
}
