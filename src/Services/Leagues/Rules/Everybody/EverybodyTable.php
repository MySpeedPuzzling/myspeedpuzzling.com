<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Everybody;

use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * What the tables of everybody share: a name, the best N and the fewest dates of their own (empty = the league's),
 * and where they stand.
 */
trait EverybodyTable
{
    public function makesTable(array $params): bool
    {
        return true;
    }

    public function name(array $params): null|string
    {
        $name = $params['name'] ?? null;

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    public function first(array $params): bool
    {
        return ($params['position'] ?? null) !== self::LAST;
    }

    /**
     * @return list<LeagueRuleParam>
     */
    private static function tableParams(): array
    {
        return [
            LeagueRuleParam::text('name', '', self::NAME_MAX),
            LeagueRuleParam::int('n', null, 1, BestNCountPolicy::WEEKS_MAX, nullable: true),
            LeagueRuleParam::int('minWeeks', null, 1, BestNCountPolicy::WEEKS_MAX, nullable: true, withHelp: true),
            LeagueRuleParam::choice('position', self::FIRST, [self::FIRST, self::LAST]),
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function count(LeagueRules $rules, array $params): LeagueRuleChoice
    {
        $own = array_filter(
            ['n' => $params['n'] ?? null, 'minWeeks' => $params['minWeeks'] ?? null],
            is_int(...),
        );

        return $own === [] ? $rules->count : $rules->count->withParams($own + $rules->count->params);
    }
}
