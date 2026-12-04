<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Scoring;

use SpeedPuzzling\Web\Results\League\LeagueTotalContext;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `points_table` (J3): a week is worth `table[place - 1]` points (0 past its end), the place in the cell's field by the
 * official ranking - shared places get the same points. A missed week is worth 0. The total is the sum of the kept
 * weeks + `participationPoints` per week played. Highest wins, every team that played is ranked.
 */
final readonly class PointsTableScoring implements LeagueScoringMode
{
    use LeagueRuleBasics;

    public const string KEY = 'points_table';
    public const array DEFAULT_TABLE = [25, 18, 15, 12, 10, 8, 6, 4, 2, 1];
    public const int PLACES_MAX = 50;
    public const int POINTS_MAX = 1000;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.scoring.points_table';
    }

    public function paramsSchema(): array
    {
        return [
            LeagueRuleParam::intList('table', self::DEFAULT_TABLE, 0, self::POINTS_MAX, self::PLACES_MAX, nonIncreasing: true),
            LeagueRuleParam::int('participationPoints', 0, 0, PointsFieldSizeScoring::PARTICIPATION_MAX),
        ];
    }

    public function explain(array $params): TranslatableMessage
    {
        $table = implode(', ', self::table($params));
        $participation = self::intParam($params, 'participationPoints', 0);

        return $participation > 0
            ? new TranslatableMessage('league.rules.scoring.points_table.explain_participation', ['%table%' => $table, '%points%' => $participation])
            : new TranslatableMessage('league.rules.scoring.points_table.explain', ['%table%' => $table]);
    }

    public function valueFormat(array $params): LeagueValueFormat
    {
        return LeagueValueFormat::Points;
    }

    public function lowerIsBetter(array $params): bool
    {
        return false;
    }

    public function comparesInField(array $params): bool
    {
        return true;
    }

    public function ranksOnlyComplete(array $params): bool
    {
        return false;
    }

    public function weekValue(StandingRoundScore $cell, array $field, array $params): int
    {
        return self::table($params)[LeagueField::place($cell, $field) - 1] ?? 0;
    }

    public function missedWeekValue(null|StandingRoundScore $missed, array $field, array $params): int
    {
        return 0;
    }

    public function total(LeagueTotalContext $context, array $params): int
    {
        return array_sum($context->keptValues) + $context->played * self::intParam($params, 'participationPoints', 0);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<int>
     */
    private static function table(array $params): array
    {
        $table = $params['table'] ?? null;

        return is_array($table) && $table !== [] ? array_values(array_map(static fn (mixed $points): int => is_int($points) ? $points : 0, $table)) : self::DEFAULT_TABLE;
    }
}
