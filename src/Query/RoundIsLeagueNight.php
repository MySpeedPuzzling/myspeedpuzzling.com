<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * Whether a round is a night of a league that nobody advances from, as one column of the statement that reads the round:
 * a league counts every night, so "Qualified" has nothing to say there until somebody is marked
 * (participants-spreadsheet.md, results-desk.md). A round an advancement step takes its entries from (competition toolkit
 * A8 - a league's final) is none.
 */
final readonly class RoundIsLeagueNight
{
    /**
     * @param string $round the alias of `competition_round`
     */
    public static function sql(string $round): string
    {
        return <<<SQL
(
    EXISTS (SELECT 1 FROM league_week_round lwr WHERE lwr.round_id = {$round}.id)
    AND NOT EXISTS (
        SELECT 1
        FROM competition_advancement_step step
        CROSS JOIN LATERAL jsonb_array_elements_text(step.source_round_ids) AS source_round(id)
        WHERE step.competition_id = {$round}.competition_id AND lower(source_round.id) = CAST({$round}.id AS TEXT)
    )
)
SQL;
    }
}
