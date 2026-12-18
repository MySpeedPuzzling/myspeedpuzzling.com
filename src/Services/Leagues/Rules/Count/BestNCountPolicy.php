<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Count;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy;
use SpeedPuzzling\Web\Value\CountBest;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\StandingDropTiming;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `best_n` (the default, J13/J14): `n` = the best N weeks count (null = all; more than the weeks = all), `dropTiming`
 * = when the others drop (`StandingDropTiming`'s values), `minWeeks` = the fewest weeks played to be ranked (0 = none),
 * `substituteNights` = whether a night played with a substitute counts (`counts`, the default) or is left out as a
 * missed week (`not_counted`).
 * How many count is the event standings' own definition, `CountBest::required()` - never a second copy.
 */
final readonly class BestNCountPolicy implements LeagueCountPolicy
{
    public const string KEY = 'best_n';
    public const string AT_END = StandingDropTiming::AtEnd->value;
    public const string EVERY_WEEK = StandingDropTiming::EveryWeek->value;
    public const int WEEKS_MAX = 60;
    public const string SUBSTITUTE_COUNTS = 'counts';
    public const string SUBSTITUTE_NOT_COUNTED = 'not_counted';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.count.best_n';
    }

    public function nameKey(): string
    {
        return $this->translationPrefix() . '.name';
    }

    public function helpKey(): string
    {
        return $this->translationPrefix() . '.help';
    }

    public function paramsSchema(): array
    {
        return [
            LeagueRuleParam::int('n', null, 1, self::WEEKS_MAX, nullable: true),
            LeagueRuleParam::choice('dropTiming', self::AT_END, [self::AT_END, self::EVERY_WEEK]),
            LeagueRuleParam::int('minWeeks', 0, 0, self::WEEKS_MAX),
            LeagueRuleParam::choice('substituteNights', self::SUBSTITUTE_COUNTS, [self::SUBSTITUTE_COUNTS, self::SUBSTITUTE_NOT_COUNTED]),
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
            // %count% picks the plural form ("The best week counts")
            ['%n%' => $n, '%count%' => $n],
        );
    }

    public function explainSeason(array $params, int $counting): TranslatableMessage
    {
        $n = self::n($params);

        if ($n === null || $n >= $counting) {
            return $this->explain($params);
        }

        return new TranslatableMessage(
            self::dropTiming($params) === self::EVERY_WEEK ? 'league.rules.count.best_n.explain_every_week_of' : 'league.rules.count.best_n.explain_at_end_of',
            ['%n%' => $n, '%count%' => $n, '%total%' => $counting],
        );
    }

    public function summary(array $params, int $counting): TranslatableMessage
    {
        $n = self::n($params);

        if ($n === null || $n >= $counting) {
            return new TranslatableMessage('league.rules.count.best_n.summary_all', ['%count%' => $counting]);
        }

        return new TranslatableMessage('league.rules.count.best_n.summary', ['%n%' => $n, '%count%' => $counting]);
    }

    public function describe(array $params, int $counting): TranslatableMessage
    {
        $n = self::n($params);

        if ($n === null || $n >= $counting) {
            return new TranslatableMessage('league.rules.count.best_n.describe_all', ['%count%' => $counting]);
        }

        return new TranslatableMessage(
            self::dropTiming($params) === self::EVERY_WEEK ? 'league.rules.count.best_n.describe_every_week' : 'league.rules.count.best_n.describe_at_end',
            ['%n%' => $n, '%count%' => $counting],
        );
    }

    public function required(int $counted, int $counting, array $params): int
    {
        return CountBest::required(self::n($params) ?? $counting, $counted, $counting, StandingDropTiming::from(self::dropTiming($params)));
    }

    public function minWeeksToRank(array $params): int
    {
        $minWeeks = $params['minWeeks'] ?? 0;

        return is_int($minWeeks) ? $minWeeks : 0;
    }

    public function substituteNightCounts(array $params): bool
    {
        return ($params['substituteNights'] ?? null) !== self::SUBSTITUTE_NOT_COUNTED;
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
