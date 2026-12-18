<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking\Rules;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `points_given`: the organiser gives every point - only imported lines count, results make none. On purpose no
 * LeagueScoringMode: those register by themselves for seasons, where nobody gives points.
 */
final readonly class PointsGivenRule implements LeagueRule
{
    use LeagueRuleBasics;

    public const string KEY = 'points_given';
    private const string FAMILY = RankingRules::SCORING;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league_ranking.rules.scoring.points_given';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league_ranking.rules.scoring.points_given.explain');
    }
}
