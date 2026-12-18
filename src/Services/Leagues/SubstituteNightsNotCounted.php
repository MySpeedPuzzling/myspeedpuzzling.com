<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * The leagues a night counts for that do not count a night played with a substitute (README "Who played", the count
 * policy's substituteNightCounts()) - their names, for "With a substitute - not counted in … (as a missed week)" where
 * the organiser or a judge marks it (results desk, judge card). Organiser side: drafts and unpublished leagues included.
 */
readonly final class SubstituteNightsNotCounted
{
    public function __construct(
        private Connection $database,
        private LeagueRulesResolver $leagueRulesResolver,
    ) {
    }

    /**
     * @return list<string> league names, by name
     */
    public function ofRound(string $roundId): array
    {
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT DISTINCT l.id, l.name, l.rules::text AS rules
FROM league_week_round lwr
INNER JOIN league_week lw ON lw.id = lwr.week_id
INNER JOIN league l ON l.id = lw.league_id
WHERE lwr.round_id = :roundId
ORDER BY l.name, l.id
SQL, ['roundId' => $roundId]);

        $names = [];

        foreach ($rows as $row) {
            /** @var array{id: string, name: string, rules: string} $row */
            $stored = json_decode($row['rules'], true);

            try {
                $count = $this->leagueRulesResolver->resolve(LeagueRules::fromArray(is_array($stored) ? $stored : []))->count;
            } catch (InvalidLeagueRules) {
                continue;
            }

            if (!$count->rule->substituteNightCounts($count->params)) {
                $names[] = $row['name'];
            }
        }

        return $names;
    }
}
