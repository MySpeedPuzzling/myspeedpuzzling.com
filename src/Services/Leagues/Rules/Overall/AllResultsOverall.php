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
 * `n` (the best N that count here, empty = the league's count rule; the drop timing stays the league's), `minWeeks` (the
 * weeks a team needs for a place here, over all its divisions; empty = the league's own minimum; each division's table
 * keeps the league's), `position` (`first` | `last` tab), `marks` (the short mark of the division under each result).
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
            LeagueRuleParam::int('minWeeks', null, 1, BestNCountPolicy::WEEKS_MAX, nullable: true, withHelp: true),
            LeagueRuleParam::choice('position', self::FIRST, [self::FIRST, self::LAST]),
            LeagueRuleParam::bool('marks', true),
        ];
    }

    /**
     * As every strategy (LeagueRuleBasics), except that `minWeeks` is kept only when set - as
     * PointsTableScoring::afterTable: a league that never asked for it stores and answers exactly what it did before.
     */
    public function validate(array $params): array
    {
        $clean = LeagueRuleParam::validateAll($this->paramsSchema(), $params, self::FAMILY);

        if ($clean['minWeeks'] === null) {
            unset($clean['minWeeks']);
        }

        return $clean;
    }

    public function explain(array $params): TranslatableMessage
    {
        $minWeeks = $this->minWeeks($params);
        $table = $this->explainTable($params);

        return $minWeeks !== null && $minWeeks > 1
            ? new TranslatableMessage('league.rules.overall.all_results.explain_min', ['%rule%' => $table, '%count%' => $minWeeks])
            : $table;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function explainTable(array $params): TranslatableMessage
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
        // Its own numbers - only those set here that the league's count rule knows
        $own = array_filter(
            ['n' => $params['n'] ?? null, 'minWeeks' => $this->minWeeks($params)],
            static fn (mixed $value, string $param): bool => is_int($value) && self::takes($count, $param),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($own === []) {
            return $count;
        }

        try {
            return new LeagueResolvedRule($count->rule, $count->rule->validate($own + $count->params));
        } catch (InvalidLeagueRules) {
            return $count;
        }
    }

    public function minWeeks(array $params): null|int
    {
        $minWeeks = $params['minWeeks'] ?? null;

        return is_int($minWeeks) ? $minWeeks : null;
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
     * Whether the league's count rule has the param to swap.
     *
     * @param LeagueResolvedRule<\SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy> $count
     */
    private static function takes(LeagueResolvedRule $count, string $name): bool
    {
        foreach ($count->rule->paramsSchema() as $param) {
            if ($param->name === $name) {
                return true;
            }
        }

        return false;
    }
}
