<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Everybody;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueEverybodyRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeaguePointsByPlace;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsTableScoring;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `own_points`: places among everybody of a date, worth points of the table's own (`table`, `participationPoints`,
 * `afterTable` as in PointsTableScoring), whatever the divisions and sides score by.
 */
final readonly class OwnPointsEverybody implements LeagueEverybodyRule, LeaguePointsByPlace
{
    use LeagueRuleBasics;
    use EverybodyTable;

    public const string KEY = 'own_points';
    public const int NAME_MAX = 40;
    public const string FIRST = 'first';
    public const string LAST = 'last';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.everybody.own_points';
    }

    public function paramsSchema(): array
    {
        return [...new PointsTableScoring()->paramsSchema(), ...self::tableParams()];
    }

    public function pointsListParam(): string
    {
        return 'table';
    }

    public function laterPlacesParam(): string
    {
        return 'afterTable';
    }

    public function pointsByPlace(array $params): array
    {
        return new PointsTableScoring()->pointsByPlace($params);
    }

    public function pointsForPlaying(array $params): int
    {
        return new PointsTableScoring()->pointsForPlaying($params);
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.everybody.own_points.explain', [
            '%name%' => $this->name($params) ?? new TranslatableMessage('league.rules.everybody.default_name'),
        ]);
    }

    public function rules(LeagueRules $rules, array $params): LeagueRules
    {
        $points = array_intersect_key($params, ['table' => true, 'participationPoints' => true, 'afterTable' => true]);

        return $rules->forEverybody(new LeagueRuleChoice(PointsTableScoring::KEY, $points), self::count($rules, $params));
    }
}
