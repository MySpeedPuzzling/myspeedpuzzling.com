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
 * `avg_top_k` (J3, Q7): each week a side scores the mean week value of its K best teams that week (fewer than K = no
 * score that week); its season score = the sum of its week scores over the weeks where every side taking part has one
 * - so a side is never ahead for a week the other could not score. Lower wins in time leagues, higher in points.
 */
final readonly class AvgTopKSides implements LeagueSideRule
{
    use LeagueRuleBasics;

    public const string KEY = 'avg_top_k';
    public const int K_DEFAULT = 3;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.sides.avg_top_k';
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::int('k', self::K_DEFAULT, 1, SumTopEqualSides::K_MAX)];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.sides.avg_top_k.explain', ['%k%' => self::intParam($params, 'k', self::K_DEFAULT)]);
    }

    public function valueFormat(LeagueValueFormat $modeFormat, array $params): LeagueValueFormat
    {
        return $modeFormat;
    }

    public function sides(LeagueTable $table, array $sideOfTeam, array $sideIds, bool $lowerIsBetter, array $params): LeagueGroupTable
    {
        $k = self::intParam($params, 'k', self::K_DEFAULT);
        $present = LeagueSideScores::present($table, $sideOfTeam, $sideIds);
        $weeks = LeagueSideScores::weekScores($table, $sideOfTeam, $present, $k, $lowerIsBetter);
        $totals = array_map(static fn (): null|int => null, $present);
        $taking = array_keys(array_filter($present));

        foreach (LeagueSideScores::countedWeekIds($table) as $weekId) {
            $all = $taking !== [] && array_all($taking, static fn (string $sideId): bool => ($weeks[$sideId][$weekId] ?? null) !== null);

            if ($all === false) {
                continue;
            }

            foreach ($taking as $sideId) {
                $totals[$sideId] = ($totals[$sideId] ?? 0) + (int) $weeks[$sideId][$weekId];
            }
        }

        return new LeagueGroupTable($table->divisionId, LeagueSideScores::ranked($totals, $lowerIsBetter, $weeks), $k);
    }
}
