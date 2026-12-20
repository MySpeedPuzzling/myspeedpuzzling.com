<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking\Rules;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `everything`: every event counts, however old.
 */
final readonly class EverythingPeriod implements RankingPeriodRule
{
    use LeagueRuleBasics;

    public const string KEY = 'everything';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league_ranking.rules.period.everything';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league_ranking.rules.period.everything.explain');
    }

    public function firstDay(DateTimeImmutable $today, array $params): null
    {
        return null;
    }
}
