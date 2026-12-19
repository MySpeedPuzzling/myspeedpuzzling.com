<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeaguePointsByPlace;

/**
 * The points by place of each division (moving-divisions.md Part 2) - "How scoring works" shows them as a table when the
 * divisions score with points of their own: a row per division on wide screens, places down on phones
 * (templates/league/_points_table.html.twig). Built from a mode that gives points by place (LeaguePointsByPlace), never
 * from a key.
 */
readonly final class LeaguePointsTable
{
    /**
     * @param non-empty-list<array{divisionId: null|string, name: string, points: list<int>, later: int, playing: int}> $rows
     */
    public function __construct(
        public array $rows,
    ) {
    }

    /**
     * @param list<LeagueDivisionInput> $divisions
     */
    public static function of(LeagueResolvedRules $rules, array $divisions): null|self
    {
        if ($rules->scoresPerDivision() === false || $divisions === []) {
            return null;
        }

        $rows = [];

        foreach ($divisions as $division) {
            $scoring = $rules->scoringFor($division->id);

            if (!$scoring->rule instanceof LeaguePointsByPlace) {
                return null;
            }

            $rows[] = ['divisionId' => $division->id, 'name' => $division->name] + $scoring->rule->pointsByPlace($scoring->params) + ['playing' => $scoring->rule->pointsForPlaying($scoring->params)];
        }

        return new self($rows);
    }

    /**
     * The places the table has columns for - the longest list.
     */
    public function places(): int
    {
        return max(array_map(static fn (array $row): int => count($row['points']), $this->rows));
    }
}
