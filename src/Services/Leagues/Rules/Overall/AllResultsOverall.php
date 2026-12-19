<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Overall;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueOverallRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `all_results` (moving-divisions.md Part 3): one more table of every team with every result from every division - each
 * date's value as its division scored it. Params: `name` (≤ 40 characters, empty = "Overall" in the reader's language),
 * `n` (the best N that count here, empty = the league's count rule; the drop timing and the minimum weeks stay the
 * league's), `position` (`first` | `last` tab), `marks` (the short mark of the division under each result).
 */
final readonly class AllResultsOverall implements LeagueOverallRule
{
    use LeagueRuleBasics;

    public const string KEY = 'all_results';
    public const int NAME_MAX = 40;
    public const string FIRST = 'first';
    public const string LAST = 'last';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.overall.all_results';
    }

    public function paramsSchema(): array
    {
        return [
            LeagueRuleParam::text('name', '', self::NAME_MAX),
            LeagueRuleParam::int('n', null, 1, BestNCountPolicy::WEEKS_MAX, nullable: true),
            LeagueRuleParam::choice('position', self::FIRST, [self::FIRST, self::LAST]),
            LeagueRuleParam::bool('marks', true),
        ];
    }

    public function explain(array $params): TranslatableMessage
    {
        $n = $params['n'] ?? null;
        $name = $this->name($params) ?? new TranslatableMessage('league.rules.overall.all_results.default_name');

        return is_int($n)
            ? new TranslatableMessage('league.rules.overall.all_results.explain_n', ['%name%' => $name, '%n%' => $n, '%count%' => $n])
            : new TranslatableMessage('league.rules.overall.all_results.explain', ['%name%' => $name]);
    }

    public function makesTable(array $params): bool
    {
        return true;
    }

    public function count(LeagueResolvedRule $count, array $params): LeagueResolvedRule
    {
        $n = $params['n'] ?? null;

        if (!is_int($n) || !self::hasN($count)) {
            return $count;
        }

        try {
            return new LeagueResolvedRule($count->rule, $count->rule->validate(['n' => $n] + $count->params));
        } catch (InvalidLeagueRules) {
            return $count;
        }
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

    public function marks(array $params): bool
    {
        return ($params['marks'] ?? true) !== false;
    }

    /**
     * Whether the league's count rule has a best N to swap.
     *
     * @param LeagueResolvedRule<\SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy> $count
     */
    private static function hasN(LeagueResolvedRule $count): bool
    {
        foreach ($count->rule->paramsSchema() as $param) {
            if ($param->name === 'n') {
                return true;
            }
        }

        return false;
    }
}
