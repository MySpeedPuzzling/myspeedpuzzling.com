<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Award;

use SpeedPuzzling\Web\Results\League\LeagueAwardEntry;
use SpeedPuzzling\Web\Results\League\LeagueAwardLine;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `best_single_week`: the fastest finished week of the season - each team's best finished score of a counted week
 * (its week cell's round), fastest first. Top `top` per division.
 */
final readonly class BestSingleWeekAward implements LeagueAward
{
    use LeagueRuleBasics;

    public const string KEY = 'best_single_week';
    public const int TOP_DEFAULT = 3;
    public const int TOP_MAX = 20;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.awards.best_single_week';
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::int('top', self::TOP_DEFAULT, 1, self::TOP_MAX)];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.awards.best_single_week.explain', ['%top%' => self::intParam($params, 'top', self::TOP_DEFAULT)]);
    }

    public function valueFormat(array $params): LeagueValueFormat
    {
        return LeagueValueFormat::Seconds;
    }

    public function award(LeagueTable $table, LeagueInput $input, array $params): LeagueAwardLine
    {
        $entries = [];

        foreach (LeagueAwardRows::visible($table, $input) as $row) {
            $best = null;

            foreach (LeagueAwardRows::finishedWeekCells($row, $input) as $cell) {
                $best = $best === null ? $cell->score->scoreSeconds : min($best, (int) $cell->score->scoreSeconds);
            }

            if ($best !== null) {
                $entries[] = new LeagueAwardEntry($row->entrantId, $best);
            }
        }

        return new LeagueAwardLine(self::KEY, $this->nameKey(), $table->divisionId, LeagueAwardRows::best($entries, true, self::intParam($params, 'top', self::TOP_DEFAULT)), $this->valueFormat($params));
    }
}
