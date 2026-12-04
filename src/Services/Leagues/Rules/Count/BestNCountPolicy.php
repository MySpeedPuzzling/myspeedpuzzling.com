<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Count;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `best_n` (the default, J13/J14): `n` = the best N weeks count (null = all; more than the weeks = all), `dropTiming`
 * = when the others drop, `minWeeks` = the fewest weeks played to be ranked (0 = none).
 *
 * - `at_end`: until every counting week is in, every score counts (required = counted - a team that missed one is
 *   listed after as "3 of 4"); then the best min(N, weeks).
 * - `every_week`: required = max(1, counted - (counting - N)), never more than counted - teams stay comparable
 *   mid-season.
 */
final readonly class BestNCountPolicy implements LeagueCountPolicy
{
    public const string KEY = 'best_n';
    public const string AT_END = 'at_end';
    public const string EVERY_WEEK = 'every_week';
    public const int WEEKS_MAX = 60;

    public function key(): string
    {
        return self::KEY;
    }

    public function nameKey(): string
    {
        return 'league.rules.count.best_n.name';
    }

    public function helpKey(): string
    {
        return 'league.rules.count.best_n.help';
    }

    public function paramsSchema(): array
    {
        return [
            LeagueRuleParam::int('n', null, 1, self::WEEKS_MAX, nullable: true),
            LeagueRuleParam::choice('dropTiming', self::AT_END, [self::AT_END, self::EVERY_WEEK]),
            LeagueRuleParam::int('minWeeks', 0, 0, self::WEEKS_MAX),
        ];
    }

    public function validate(array $params): array
    {
        return LeagueRuleParam::validateAll($this->paramsSchema(), $params, 'count');
    }

    public function explain(array $params): TranslatableMessage
    {
        $n = self::n($params);

        if ($n === null) {
            return new TranslatableMessage('league.rules.count.best_n.explain_all');
        }

        return new TranslatableMessage(
            self::dropTiming($params) === self::EVERY_WEEK ? 'league.rules.count.best_n.explain_every_week' : 'league.rules.count.best_n.explain_at_end',
            ['%n%' => $n],
        );
    }

    public function required(int $counted, int $counting, array $params): int
    {
        $n = self::n($params);
        $best = $n === null ? $counting : min($n, $counting);

        if (self::dropTiming($params) === self::AT_END) {
            return $counted < $counting ? $counted : $best;
        }

        return min($counted, max(1, $counted - ($counting - $best)));
    }

    public function minWeeksToRank(array $params): int
    {
        $minWeeks = $params['minWeeks'] ?? 0;

        return is_int($minWeeks) ? $minWeeks : 0;
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function n(array $params): null|int
    {
        $n = $params['n'] ?? null;

        return is_int($n) ? $n : null;
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function dropTiming(array $params): string
    {
        return ($params['dropTiming'] ?? null) === self::EVERY_WEEK ? self::EVERY_WEEK : self::AT_END;
    }
}
