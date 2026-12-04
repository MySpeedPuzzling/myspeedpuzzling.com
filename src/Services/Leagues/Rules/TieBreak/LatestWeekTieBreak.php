<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak;

use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTieBreakContext;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `latest_week`: equal totals - the team better in the latest week goes first; equal there (or neither valued), the
 * week before, and so on. A team with a value in a week where the other has none goes first.
 */
final readonly class LatestWeekTieBreak implements LeagueTieBreak
{
    use LeagueRuleBasics;

    public const string KEY = 'latest_week';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.tie_breaks.latest_week';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.tie_breaks.latest_week.explain');
    }

    public function compare(LeagueRow $a, LeagueRow $b, LeagueTieBreakContext $context, array $params): int
    {
        foreach (array_reverse($context->weekIds) as $weekId) {
            $aValue = ($a->cells[$weekId] ?? null)?->value;
            $bValue = ($b->cells[$weekId] ?? null)?->value;

            if ($aValue === $bValue) {
                continue;
            }

            if ($aValue === null || $bValue === null) {
                return $aValue === null ? 1 : -1;
            }

            return $context->lowerIsBetter ? $aValue <=> $bValue : $bValue <=> $aValue;
        }

        return 0;
    }

}
