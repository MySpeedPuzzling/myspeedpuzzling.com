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
 * `percent_of_best` (J3): a week is worth 10000 × the best finished score of the cell's field ÷ its score (basis
 * points: 10000 = 100 % - the fastest team of the field gets 100 %). An unfinished week and a missed week are worth 0.
 * The total is the sum of the kept weeks ÷ the weeks that count now (`required` - a missed week pulls the average
 * down). Highest wins, every team that played is ranked.
 */
final readonly class PercentOfBestScoring implements LeagueScoringMode
{
    use LeagueRuleBasics;

    public const string KEY = 'percent_of_best';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.scoring.percent_of_best';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.scoring.percent_of_best.explain');
    }

    public function valueFormat(array $params): LeagueValueFormat
    {
        return LeagueValueFormat::BasisPoints;
    }

    public function lowerIsBetter(array $params): bool
    {
        return false;
    }

    public function comparesInField(array $params): bool
    {
        return true;
    }

    public function ranksOnlyComplete(array $params): bool
    {
        return false;
    }

    public function weekValue(StandingRoundScore $cell, array $field, array $params): int
    {
        return LeagueField::percentOf($cell, LeagueField::bestFinished($field));
    }

    public function missedWeekValue(null|StandingRoundScore $missed, array $field, array $params): int
    {
        return 0;
    }

    public function total(LeagueTotalContext $context, array $params): int
    {
        return (int) round(array_sum($context->keptValues) / max(1, $context->required));
    }
}
