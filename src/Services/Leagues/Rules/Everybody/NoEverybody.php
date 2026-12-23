<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Everybody;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueEverybodyRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `none` (the default): no such table - a league that sets nothing stores and renders exactly as before.
 */
final readonly class NoEverybody implements LeagueEverybodyRule
{
    use LeagueRuleBasics;

    public const string KEY = 'none';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.everybody.none';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.everybody.none.explain');
    }

    public function makesTable(array $params): bool
    {
        return false;
    }

    public function rules(LeagueRules $rules, array $params): LeagueRules
    {
        return $rules;
    }

    public function name(array $params): null|string
    {
        return null;
    }

    public function first(array $params): bool
    {
        return true;
    }
}
