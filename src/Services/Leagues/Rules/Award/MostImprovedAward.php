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
 * `most_improved` (J3, Q15): pieces per minute (× 100) of the team's last finished week minus its first one, with at
 * least two finished weeks whose pieces are known; only teams that improved. Top `top` per division.
 */
final readonly class MostImprovedAward implements LeagueAward
{
    use LeagueRuleBasics;

    public const string KEY = 'most_improved';
    public const int TOP_DEFAULT = 3;
    public const int TOP_MAX = 20;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.awards.most_improved';
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::int('top', self::TOP_DEFAULT, 1, self::TOP_MAX)];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.awards.most_improved.explain', ['%top%' => self::intParam($params, 'top', self::TOP_DEFAULT)]);
    }

    public function valueFormat(array $params): LeagueValueFormat
    {
        return LeagueValueFormat::Hundredths;
    }

    public function award(LeagueTable $table, LeagueInput $input, array $params): LeagueAwardLine
    {
        $entries = [];

        foreach (LeagueAwardRows::visible($table, $input) as $row) {
            $paces = [];

            foreach (LeagueAwardRows::finishedWeekCells($row, $input) as $cell) {
                if ($cell->piecesCount !== null && $cell->piecesCount > 0) {
                    $paces[] = (int) round($cell->piecesCount * 6000 / (int) $cell->score->scoreSeconds);
                }
            }

            if (count($paces) >= 2 && $paces[count($paces) - 1] > $paces[0]) {
                $entries[] = new LeagueAwardEntry($row->entrantId, $paces[count($paces) - 1] - $paces[0]);
            }
        }

        return new LeagueAwardLine(self::KEY, $this->nameKey(), $table->divisionId, LeagueAwardRows::best($entries, false, self::intParam($params, 'top', self::TOP_DEFAULT)), $this->valueFormat($params));
    }
}
