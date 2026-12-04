<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Sides;

use SpeedPuzzling\Web\Results\League\LeagueGroupRow;
use SpeedPuzzling\Web\Results\League\LeagueGroupTable;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRule;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `sum_top_equal` (the default, J16): K = the number of ranked teams of the smaller side in the division table (`k`
 * set = at most k); a side's score = the sum of the totals (after the drop) of its K best ranked teams. Only the sides
 * with a team in the division take part; when one of them has no ranked team yet, K = 0 and no side has a score (the
 * other side never wins alone). The top 3 per side is the calculator's.
 */
final readonly class SumTopEqualSides implements LeagueSideRule
{
    public const string KEY = 'sum_top_equal';
    public const int K_MAX = 50;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.sides.sum_top_equal';
    }

    public function nameKey(): string
    {
        return $this->translationPrefix() . '.name';
    }

    public function helpKey(): string
    {
        return $this->translationPrefix() . '.help';
    }

    public function valueFormat(LeagueValueFormat $modeFormat, array $params): LeagueValueFormat
    {
        return $modeFormat;
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::int('k', null, 1, self::K_MAX, nullable: true)];
    }

    public function validate(array $params): array
    {
        return LeagueRuleParam::validateAll($this->paramsSchema(), $params, 'sides');
    }

    public function explain(array $params): TranslatableMessage
    {
        $k = $params['k'] ?? null;

        return is_int($k)
            ? new TranslatableMessage('league.rules.sides.sum_top_equal.explain_k', ['%k%' => $k])
            : new TranslatableMessage('league.rules.sides.sum_top_equal.explain');
    }

    public function sides(LeagueTable $table, array $sideOfTeam, array $sideIds, bool $lowerIsBetter, array $params): LeagueGroupTable
    {
        $ranked = array_fill_keys($sideIds, []);
        $present = [];

        foreach ($table->rows as $row) {
            $sideId = $sideOfTeam[$row->entrantId] ?? null;

            if ($sideId === null || !array_key_exists($sideId, $ranked)) {
                continue;
            }

            $present[$sideId] = true;

            if ($row->rank !== null && $row->total !== null) {
                $ranked[$sideId][] = $row;
            }
        }

        $counts = array_map(static fn (string $sideId): int => count($ranked[$sideId]), array_map(strval(...), array_keys($present)));
        $k = $counts === [] || min($counts) === 0 ? null : min($counts);
        $paramK = $params['k'] ?? null;

        if ($k !== null && is_int($paramK)) {
            $k = min($k, $paramK);
        }

        $scores = [];

        // Only the sides with a team in the division are listed - a side of the other division is no row here
        foreach (array_intersect_key($ranked, $present) as $sideId => $rows) {
            $scores[$sideId] = $k === null || $rows === []
                ? null
                : array_sum(array_map(static fn (LeagueRow $row): int => (int) $row->total, array_slice($rows, 0, $k)));
        }

        return new LeagueGroupTable($table->divisionId, self::ranked($scores, $lowerIsBetter), $k);
    }

    /**
     * @param array<string, null|int> $scores by side id, in the sides' order
     *
     * @return list<LeagueGroupRow> by rank (equal scores share it), sides without a score last
     */
    private static function ranked(array $scores, bool $lowerIsBetter): array
    {
        $withScore = array_filter($scores, static fn (null|int $score): bool => $score !== null);
        uasort($withScore, static fn (int $a, int $b): int => $lowerIsBetter ? $a <=> $b : $b <=> $a);
        $rows = [];
        $rank = 0;
        $previous = null;

        foreach ($withScore as $sideId => $score) {
            $position = count($rows) + 1;
            $rank = $score === $previous ? $rank : $position;
            $previous = $score;
            $rows[] = new LeagueGroupRow((string) $sideId, $rank, $score, []);
        }

        foreach ($scores as $sideId => $score) {
            if ($score === null) {
                $rows[] = new LeagueGroupRow((string) $sideId, null, null, []);
            }
        }

        return $rows;
    }
}
