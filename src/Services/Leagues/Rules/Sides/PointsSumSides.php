<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Sides;

use SpeedPuzzling\Web\Results\League\LeagueGroupTable;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRule;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `points_sum` (J3, Q7): a side scores the sum of the totals of its K best ranked teams (`k` null = every ranked team -
 * a bigger side adds more, which is the point in a points league). Lower wins in time leagues, higher in points.
 */
final readonly class PointsSumSides implements LeagueSideRule
{
    use LeagueRuleBasics;

    public const string KEY = 'points_sum';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.sides.points_sum';
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::int('k', null, 1, SumTopEqualSides::K_MAX, nullable: true)];
    }

    public function explain(array $params): TranslatableMessage
    {
        $k = $params['k'] ?? null;

        return is_int($k)
            ? new TranslatableMessage('league.rules.sides.points_sum.explain_k', ['%k%' => $k])
            : new TranslatableMessage('league.rules.sides.points_sum.explain');
    }

    public function valueFormat(LeagueValueFormat $modeFormat, array $params): LeagueValueFormat
    {
        return $modeFormat;
    }

    public function sides(LeagueTable $table, array $sideOfTeam, array $sideIds, bool $lowerIsBetter, array $params): LeagueGroupTable
    {
        $k = $params['k'] ?? null;
        $k = is_int($k) ? $k : null;
        $present = LeagueSideScores::present($table, $sideOfTeam, $sideIds);

        return new LeagueGroupTable($table->divisionId, LeagueSideScores::ranked(LeagueSideScores::sumOfBest($table, $sideOfTeam, $present, $k), $lowerIsBetter), $k);
    }
}
