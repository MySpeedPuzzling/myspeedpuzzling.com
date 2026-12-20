<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak;

use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTieBreakContext;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `countback`: equal totals - both teams' values of the weeks they played (a result counted for the week, dropped ones
 * too) sorted best first, compared one by one; the first difference decides ("the most best placements": two weeks of
 * 39 points beat one). When one list runs out first with everything equal so far, the team with more played weeks goes
 * first. A missed week's value (0 points, a penalty time) is no placement: it is never in the list. "Played" = the cell
 * comes from a result (`roundId` set, as `most_week_wins` reads it) - the status alone cannot tell, a missed week's
 * value that is not kept is `Dropped` too.
 */
final readonly class CountbackTieBreak implements LeagueTieBreak
{
    use LeagueRuleBasics;

    public const string KEY = 'countback';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.tie_breaks.countback';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.tie_breaks.countback.explain');
    }

    public function compare(LeagueRow $a, LeagueRow $b, LeagueTieBreakContext $context, array $params): int
    {
        $aValues = self::bestFirst($a, $context->lowerIsBetter);
        $bValues = self::bestFirst($b, $context->lowerIsBetter);
        $length = min(count($aValues), count($bValues));

        for ($i = 0; $i < $length; $i++) {
            if ($aValues[$i] !== $bValues[$i]) {
                return $context->lowerIsBetter ? $aValues[$i] <=> $bValues[$i] : $bValues[$i] <=> $aValues[$i];
            }
        }

        // More played weeks goes first
        return count($bValues) <=> count($aValues);
    }

    /**
     * @return list<int>
     */
    private static function bestFirst(LeagueRow $row, bool $lowerIsBetter): array
    {
        $values = [];

        foreach ($row->cells as $cell) {
            if ($cell->value !== null && $cell->roundId !== null) {
                $values[] = $cell->value;
            }
        }

        $lowerIsBetter ? sort($values) : rsort($values);

        return $values;
    }
}
