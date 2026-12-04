<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Scoring;

use SpeedPuzzling\Web\Results\League\LeagueTotalContext;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `total_time` (the default, J13): the week value is the round score in seconds (time + penalty; unfinished = the limit
 * + the penalty per missing piece), the total is the sum of the kept weeks, the lowest total wins.
 */
final readonly class TotalTimeScoring implements LeagueScoringMode
{
    public const string KEY = 'total_time';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.scoring.total_time';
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
        return LeagueRuleParam::validateAll($this->paramsSchema(), $params, 'scoring');
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.scoring.total_time.explain');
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
        return array_sum($context->keptValues);
    }
}
