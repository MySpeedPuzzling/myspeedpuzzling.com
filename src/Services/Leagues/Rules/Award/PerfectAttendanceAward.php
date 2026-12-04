<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Award;

use SpeedPuzzling\Web\Results\League\LeagueAwardEntry;
use SpeedPuzzling\Web\Results\League\LeagueAwardLine;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `perfect_attendance`: every team that played every week counted so far (value = those weeks), in table order - no
 * cut.
 */
final readonly class PerfectAttendanceAward implements LeagueAward
{
    use LeagueRuleBasics;

    public const string KEY = 'perfect_attendance';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.awards.perfect_attendance';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.awards.perfect_attendance.explain');
    }

    public function valueFormat(array $params): LeagueValueFormat
    {
        return LeagueValueFormat::Count;
    }

    public function award(LeagueTable $table, LeagueInput $input, array $params): LeagueAwardLine
    {
        $entries = [];

        if ($table->weeksCounted > 0) {
            foreach (LeagueAwardRows::visible($table, $input) as $row) {
                if ($row->played >= $table->weeksCounted) {
                    $entries[] = new LeagueAwardEntry($row->entrantId, $row->played);
                }
            }
        }

        return new LeagueAwardLine(self::KEY, $this->nameKey(), $table->divisionId, $entries, $this->valueFormat($params));
    }
}
