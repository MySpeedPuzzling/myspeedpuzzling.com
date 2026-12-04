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
 * `weeks_won` (J3, Q7): each week the side with the best mean week value of its K best teams wins it (equal = a win
 * for each; a side with fewer than K values that week cannot win it); the season score = weeks won, most wins first.
 * The week columns hold 1 for a win, 0 otherwise (null = no score that week).
 */
final readonly class WeeksWonSides implements LeagueSideRule
{
    use LeagueRuleBasics;

    public const string KEY = 'weeks_won';
    public const int K_DEFAULT = 3;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.sides.weeks_won';
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::int('k', self::K_DEFAULT, 1, SumTopEqualSides::K_MAX)];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.sides.weeks_won.explain', ['%k%' => self::intParam($params, 'k', self::K_DEFAULT)]);
    }

    public function valueFormat(LeagueValueFormat $modeFormat, array $params): LeagueValueFormat
    {
        return LeagueValueFormat::Count;
    }

    public function sides(LeagueTable $table, array $sideOfTeam, array $sideIds, bool $lowerIsBetter, array $params): LeagueGroupTable
    {
        $k = self::intParam($params, 'k', self::K_DEFAULT);
        $present = LeagueSideScores::present($table, $sideOfTeam, $sideIds);
        $scores = LeagueSideScores::weekScores($table, $sideOfTeam, $present, $k, $lowerIsBetter);
        $taking = array_keys(array_filter($present));
        $totals = array_map(static fn (bool $isPresent): null|int => $isPresent ? 0 : null, $present);
        $weeks = [];

        foreach (LeagueSideScores::countedWeekIds($table) as $weekId) {
            $best = null;

            foreach ($taking as $sideId) {
                $score = $scores[$sideId][$weekId] ?? null;

                if ($score !== null && ($best === null || ($lowerIsBetter ? $score < $best : $score > $best))) {
                    $best = $score;
                }
            }

            foreach ($taking as $sideId) {
                $score = $scores[$sideId][$weekId] ?? null;
                $won = $score !== null && $score === $best;
                $weeks[$sideId][$weekId] = $score === null ? null : ($won ? 1 : 0);
                $totals[$sideId] = (int) $totals[$sideId] + ($won ? 1 : 0);
            }
        }

        return new LeagueGroupTable($table->divisionId, LeagueSideScores::ranked($totals, false, $weeks), $k);
    }
}
