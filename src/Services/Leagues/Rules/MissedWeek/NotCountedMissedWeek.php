<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\MissedWeek;

use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRule;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `not_counted` (the default, J13): a missed week has no value - with best N it is the first one dropped ("becomes
 * their lowest score").
 */
final readonly class NotCountedMissedWeek implements LeagueMissedWeekRule
{
    public const string KEY = 'not_counted';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.missed_week.not_counted';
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
        return [];
    }

    public function validate(array $params): array
    {
        return LeagueRuleParam::validateAll($this->paramsSchema(), $params, 'missedWeek');
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.missed_week.not_counted.explain');
    }

    public function missedScore(array $weekField, null|LeagueWeekLimit $limit, array $params): null|StandingRoundScore
    {
        return null;
    }
}
