<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Scoring;

use SpeedPuzzling\Web\Results\League\LeagueTotalContext;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeaguePointsByPlace;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `points_table` (J3): a week is worth `table[place - 1]` points, the place in the cell's field by the official ranking -
 * shared places get the same points. Past the end of the table (`afterTable`, moving-divisions.md Part 2): 0 (`zero`,
 * the default) or the table's last number again (`last`). A missed week is worth 0. The total is the sum of the kept
 * weeks + `participationPoints` per week played. Highest wins, every team that played is ranked.
 */
final readonly class PointsTableScoring implements LeagueScoringMode, LeaguePointsByPlace
{
    use LeagueRuleBasics;

    public const string KEY = 'points_table';
    public const array DEFAULT_TABLE = [25, 18, 15, 12, 10, 8, 6, 4, 2, 1];
    public const int PLACES_MAX = 50;
    public const int POINTS_MAX = 1000;
    public const string AFTER_TABLE_ZERO = 'zero';
    public const string AFTER_TABLE_LAST = 'last';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.scoring.points_table';
    }

    public function paramsSchema(): array
    {
        return [
            LeagueRuleParam::intList('table', self::DEFAULT_TABLE, 0, self::POINTS_MAX, self::PLACES_MAX, nonIncreasing: true),
            LeagueRuleParam::int('participationPoints', 0, 0, PointsFieldSizeScoring::PARTICIPATION_MAX),
            LeagueRuleParam::choice('afterTable', self::AFTER_TABLE_ZERO, [self::AFTER_TABLE_ZERO, self::AFTER_TABLE_LAST]),
        ];
    }

    /**
     * As every strategy (LeagueRuleBasics), except that `afterTable` is kept only when `last`: absent = `zero`, so a
     * league whose organiser never chose stores, and answers in API v1 / the internal API, exactly what it did before
     * the choice existed - also after a settings save.
     */
    public function validate(array $params): array
    {
        $clean = LeagueRuleParam::validateAll($this->paramsSchema(), $params, self::FAMILY);

        if ($clean['afterTable'] === self::AFTER_TABLE_ZERO) {
            unset($clean['afterTable']);
        }

        return $clean;
    }

    public function explain(array $params): TranslatableMessage
    {
        $table = self::table($params);
        $participation = self::intParam($params, 'participationPoints', 0);
        // "…; every later place 31" - only when the later places get something
        $last = self::afterTableLast($params) ? $table[count($table) - 1] : 0;
        $parameters = ['%table%' => implode(', ', $table)]
            + ($participation > 0 ? ['%points%' => $participation] : [])
            + ($last > 0 ? ['%last%' => $last] : []);
        $key = 'league.rules.scoring.points_table.explain' . ($participation > 0 ? '_participation' : '') . ($last > 0 ? '_last' : '');

        return new TranslatableMessage($key, $parameters);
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
        $table = self::table($params);

        return $table[LeagueField::place($cell, $field) - 1] ?? (self::afterTableLast($params) ? $table[count($table) - 1] : 0);
    }

    public function missedWeekValue(null|StandingRoundScore $missed, array $field, array $params): int
    {
        return 0;
    }

    public function total(LeagueTotalContext $context, array $params): int
    {
        return array_sum($context->keptValues) + $context->played * self::intParam($params, 'participationPoints', 0);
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
        $table = self::table($params);

        return ['points' => $table, 'later' => self::afterTableLast($params) ? $table[count($table) - 1] : 0];
    }

    public function pointsForPlaying(array $params): int
    {
        return self::intParam($params, 'participationPoints', 0);
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function afterTableLast(array $params): bool
    {
        return ($params['afterTable'] ?? null) === self::AFTER_TABLE_LAST;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return non-empty-list<int>
     */
    private static function table(array $params): array
    {
        $table = $params['table'] ?? null;

        return is_array($table) && $table !== [] ? array_values(array_map(static fn (mixed $points): int => is_int($points) ? $points : 0, $table)) : self::DEFAULT_TABLE;
    }
}
