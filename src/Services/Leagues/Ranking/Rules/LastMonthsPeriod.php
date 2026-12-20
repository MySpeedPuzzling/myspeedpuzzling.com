<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking\Rules;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `last_months`: the last N months, the same day N months ago included - an event of 17 December 2024 counts in a
 * ranking of 24 months through 17 December 2026 and drops out at that midnight. A month without that day ends on its last
 * one (29 February minus 12 months = 28 February), never in the next month as PHP's own month arithmetic has it.
 */
final readonly class LastMonthsPeriod implements RankingPeriodRule
{
    use LeagueRuleBasics;

    public const string KEY = 'last_months';
    public const int MONTHS_DEFAULT = 24;
    public const int MONTHS_MAX = 120;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league_ranking.rules.period.last_months';
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::int('months', self::MONTHS_DEFAULT, 1, self::MONTHS_MAX)];
    }

    public function explain(array $params): TranslatableMessage
    {
        $months = self::intParam($params, 'months', self::MONTHS_DEFAULT);

        return $months % 12 === 0
            ? new TranslatableMessage('league_ranking.rules.period.last_months.explain_years', ['%count%' => intdiv($months, 12)])
            : new TranslatableMessage('league_ranking.rules.period.last_months.explain', ['%count%' => $months]);
    }

    public function firstDay(DateTimeImmutable $today, array $params): DateTimeImmutable
    {
        $months = (int) $today->format('Y') * 12 + (int) $today->format('n') - 1 - self::intParam($params, 'months', self::MONTHS_DEFAULT);
        $firstOfMonth = $today->setDate(intdiv($months, 12), $months % 12 + 1, 1)->setTime(0, 0);

        return $firstOfMonth->setDate((int) $firstOfMonth->format('Y'), (int) $firstOfMonth->format('n'), min((int) $today->format('j'), (int) $firstOfMonth->format('t')));
    }
}
