<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Award;

use SpeedPuzzling\Web\Results\League\LeagueAwardEntry;
use SpeedPuzzling\Web\Results\League\LeagueAwardLine;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwardNeedsExpectations;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `vs_expected` (J3, Q1): time against the expected time of the puzzle each team solved - per finished week the
 * puzzle's expected seconds ÷ the team's score (basis points, 10000 = as expected, more = faster), averaged over the
 * team's weeks that have an expected time. The expected time = the puzzle's median for the league's category from
 * players' own times (suspicious ones left out), only with at least GetLeaguePuzzleExpectations::MIN_SOLVES of them -
 * a week on a puzzle without one is skipped. Top `top` per division.
 */
final readonly class VsExpectedAward implements LeagueAward, LeagueAwardNeedsExpectations
{
    use LeagueRuleBasics;

    public const string KEY = 'vs_expected';
    public const int TOP_DEFAULT = 3;
    public const int TOP_MAX = 20;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.awards.vs_expected';
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::int('top', self::TOP_DEFAULT, 1, self::TOP_MAX)];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.awards.vs_expected.explain', ['%top%' => self::intParam($params, 'top', self::TOP_DEFAULT)]);
    }

    public function valueFormat(array $params): LeagueValueFormat
    {
        return LeagueValueFormat::BasisPoints;
    }

    public function award(LeagueTable $table, LeagueInput $input, array $params): LeagueAwardLine
    {
        $entries = [];

        foreach (LeagueAwardRows::visible($table, $input) as $row) {
            $ratios = [];

            foreach (LeagueAwardRows::finishedWeekCells($row, $input) as $cell) {
                if ($cell->expectedSeconds !== null && $cell->expectedSeconds > 0) {
                    $ratios[] = 10000 * $cell->expectedSeconds / (int) $cell->score->scoreSeconds;
                }
            }

            if ($ratios !== []) {
                $entries[] = new LeagueAwardEntry($row->entrantId, (int) round(array_sum($ratios) / count($ratios)));
            }
        }

        return new LeagueAwardLine(self::KEY, $this->nameKey(), $table->divisionId, LeagueAwardRows::best($entries, false, self::intParam($params, 'top', self::TOP_DEFAULT)), $this->valueFormat($params));
    }
}
