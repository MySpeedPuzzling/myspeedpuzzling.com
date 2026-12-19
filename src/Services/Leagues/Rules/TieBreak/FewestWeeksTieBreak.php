<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak;

use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTieBreakContext;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `fewest_weeks`: equal totals - the team that played fewer of the table's weeks goes first (the same total with fewer
 * tries): LeagueRow::$played - in a division table the weeks played there, in the overall table the weeks played
 * anywhere; a week of a substitute that does not count is not played. Any scoring mode.
 */
final readonly class FewestWeeksTieBreak implements LeagueTieBreak
{
    use LeagueRuleBasics;

    public const string KEY = 'fewest_weeks';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.tie_breaks.fewest_weeks';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.tie_breaks.fewest_weeks.explain');
    }

    public function compare(LeagueRow $a, LeagueRow $b, LeagueTieBreakContext $context, array $params): int
    {
        return $a->played <=> $b->played;
    }
}
