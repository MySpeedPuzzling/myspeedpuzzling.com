<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Overall;

use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueOverallRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `none` (the default): every division has its own table, nothing across them - a league that sets nothing stores and
 * renders exactly as before the overall existed (LeagueRules stores the family only when it is not this one).
 */
final readonly class NoOverall implements LeagueOverallRule
{
    use LeagueRuleBasics;

    public const string KEY = 'none';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.overall.none';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.overall.none.explain');
    }

    public function makesTable(array $params): bool
    {
        return false;
    }

    public function count(LeagueResolvedRule $count, array $params): LeagueResolvedRule
    {
        return $count;
    }

    public function minWeeks(array $params): null|int
    {
        return null;
    }

    public function name(array $params): null|string
    {
        return null;
    }

    public function first(array $params): bool
    {
        return true;
    }

    public function marks(array $params): bool
    {
        return false;
    }
}
