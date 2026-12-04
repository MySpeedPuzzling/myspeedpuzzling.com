<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak;

use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTieBreakContext;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `best_week` (plan §3.2.8): equal totals - the team with the better single week value goes first (any week valued,
 * dropped ones too; a team without one goes after).
 */
final readonly class BestWeekTieBreak implements LeagueTieBreak
{
    use LeagueRuleBasics;

    public const string KEY = 'best_week';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.tie_breaks.best_week';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.tie_breaks.best_week.explain');
    }

    public function compare(LeagueRow $a, LeagueRow $b, LeagueTieBreakContext $context, array $params): int
    {
        $best = static function (LeagueRow $row) use ($context): null|int {
            $best = null;

            foreach ($row->cells as $cell) {
                if ($cell->value !== null && ($best === null || ($context->lowerIsBetter ? $cell->value < $best : $cell->value > $best))) {
                    $best = $cell->value;
                }
            }

            return $best;
        };
        $aBest = $best($a);
        $bBest = $best($b);

        return match (true) {
            $aBest === $bBest => 0,
            $aBest === null => 1,
            $bBest === null => -1,
            default => $context->lowerIsBetter ? $aBest <=> $bBest : $bBest <=> $aBest,
        };
    }

}
