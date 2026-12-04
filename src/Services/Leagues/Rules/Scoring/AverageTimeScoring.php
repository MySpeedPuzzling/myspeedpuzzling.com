<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Scoring;

use SpeedPuzzling\Web\Results\League\LeagueTotalContext;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `average_time` (J3): the week value is the round score in seconds, like total_time; the total is the average of the
 * kept weeks (rounded to the second) - a team is ranked once it has the weeks that count (plan §3.2.7, #18).
 */
final readonly class AverageTimeScoring implements LeagueScoringMode
{
    use LeagueRuleBasics;

    public const string KEY = 'average_time';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.scoring.average_time';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.scoring.average_time.explain');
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
        return $context->keptValues === [] ? 0 : (int) round(array_sum($context->keptValues) / count($context->keptValues));
    }
}
