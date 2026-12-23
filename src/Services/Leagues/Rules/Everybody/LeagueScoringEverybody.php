<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Everybody;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueEverybodyRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `league_scoring`: everybody in one field, scored the way the league scores (total time, average, points …).
 */
final readonly class LeagueScoringEverybody implements LeagueEverybodyRule
{
    use LeagueRuleBasics;
    use EverybodyTable;

    public const string KEY = 'league_scoring';
    public const int NAME_MAX = 40;
    public const string FIRST = 'first';
    public const string LAST = 'last';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.everybody.league_scoring';
    }

    public function paramsSchema(): array
    {
        return self::tableParams();
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.everybody.league_scoring.explain', [
            '%name%' => $this->name($params) ?? new TranslatableMessage('league.rules.everybody.default_name'),
        ]);
    }

    public function rules(LeagueRules $rules, array $params): LeagueRules
    {
        return $rules->forEverybody($rules->scoring, self::count($rules, $params));
    }
}
