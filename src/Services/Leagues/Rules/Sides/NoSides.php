<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Sides;

use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRule;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `none`: the sides are not compared - each has its own teams (and, side-tables.md, its own tables), nothing is a side
 * against a side.
 */
final readonly class NoSides implements LeagueSideRule
{
    use LeagueRuleBasics;

    public const string KEY = 'none';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.sides.none';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.sides.none.explain');
    }

    public function valueFormat(LeagueValueFormat $modeFormat, array $params): LeagueValueFormat
    {
        return $modeFormat;
    }

    public function sides(LeagueTable $table, array $sideOfTeam, array $sideIds, bool $lowerIsBetter, array $params): null
    {
        return null;
    }
}
