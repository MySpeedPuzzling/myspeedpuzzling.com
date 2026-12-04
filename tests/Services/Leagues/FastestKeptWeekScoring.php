<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueTotalContext;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Made up for the test: the total is the fastest of the kept weeks.
 */
final readonly class FastestKeptWeekScoring implements LeagueScoringMode
{
    use LeagueRuleBasics;

    public const string KEY = 'test_fastest_kept_week';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.scoring.' . self::KEY;
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.scoring.' . self::KEY . '.explain');
    }

    public function valueFormat(array $params): LeagueValueFormat
    {
        return LeagueValueFormat::Seconds;
    }

    public function lowerIsBetter(array $params): bool
    {
        return true;
    }

    public function comparesInField(array $params): bool
    {
        return false;
    }

    public function ranksOnlyComplete(array $params): bool
    {
        return true;
    }

    public function weekValue(StandingRoundScore $cell, array $field, array $params): null|int
    {
        return $cell->scoreSeconds;
    }

    public function missedWeekValue(null|StandingRoundScore $missed, array $field, array $params): null|int
    {
        return $missed?->scoreSeconds;
    }

    public function total(LeagueTotalContext $context, array $params): int
    {
        return $context->keptValues === [] ? 0 : min($context->keptValues);
    }
}
