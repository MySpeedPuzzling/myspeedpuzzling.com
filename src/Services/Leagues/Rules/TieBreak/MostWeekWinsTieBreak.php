<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak;

use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTieBreakContext;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `most_week_wins`: equal totals - the team that had the best value of its division in more weeks goes first (a week
 * shared by equal best values is a win for each of them; played weeks only, a missed week never wins).
 */
final readonly class MostWeekWinsTieBreak implements LeagueTieBreak
{
    use LeagueRuleBasics;

    public const string KEY = 'most_week_wins';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.tie_breaks.most_week_wins';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.tie_breaks.most_week_wins.explain');
    }

    public function compare(LeagueRow $a, LeagueRow $b, LeagueTieBreakContext $context, array $params): int
    {
        $wins = self::wins($context);

        return ($wins[$b->entrantId] ?? 0) <=> ($wins[$a->entrantId] ?? 0);
    }

    /**
     * @return array<string, int> team id => weeks won
     */
    private static function wins(LeagueTieBreakContext $context): array
    {
        $wins = [];

        foreach ($context->weekIds as $weekId) {
            $best = null;
            $winners = [];

            foreach ($context->rows as $row) {
                $cell = $row->cells[$weekId] ?? null;

                if ($cell === null || $cell->value === null || $cell->roundId === null) {
                    continue;
                }

                if ($best === null || ($context->lowerIsBetter ? $cell->value < $best : $cell->value > $best)) {
                    $best = $cell->value;
                    $winners = [$row->entrantId];
                } elseif ($cell->value === $best) {
                    $winners[] = $row->entrantId;
                }
            }

            foreach ($winners as $winner) {
                $wins[$winner] = ($wins[$winner] ?? 0) + 1;
            }
        }

        return $wins;
    }
}
