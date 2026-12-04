<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Scoring;

use SpeedPuzzling\Web\Results\League\LeagueTotalContext;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `points_field_size` (J3): a week is worth F − place + 1 points, F = the teams in the cell's field (the same puzzle,
 * else the week - J15), the place by the official ranking (finished by time, unfinished by pieces placed). A missed
 * week is worth 0. The total is the sum of the kept weeks + `participationPoints` per week played. Highest wins, every
 * team that played is ranked.
 */
final readonly class PointsFieldSizeScoring implements LeagueScoringMode
{
    use LeagueRuleBasics;

    public const string KEY = 'points_field_size';
    public const int PARTICIPATION_MAX = 100;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.scoring.points_field_size';
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::int('participationPoints', 0, 0, self::PARTICIPATION_MAX)];
    }

    public function explain(array $params): TranslatableMessage
    {
        $participation = self::intParam($params, 'participationPoints', 0);

        return $participation > 0
            ? new TranslatableMessage('league.rules.scoring.points_field_size.explain_participation', ['%points%' => $participation])
            : new TranslatableMessage('league.rules.scoring.points_field_size.explain');
    }

    public function valueFormat(array $params): LeagueValueFormat
    {
        return LeagueValueFormat::Points;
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
        return max(0, count($field) - LeagueField::place($cell, $field) + 1);
    }

    public function missedWeekValue(null|StandingRoundScore $missed, array $field, array $params): int
    {
        return 0;
    }

    public function total(LeagueTotalContext $context, array $params): int
    {
        return array_sum($context->keptValues) + $context->played * self::intParam($params, 'participationPoints', 0);
    }
}
