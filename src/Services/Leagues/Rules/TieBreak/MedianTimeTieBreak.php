<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\TieBreak;

use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTieBreakContext;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `median_time`: equal totals - the team with the lower median solving time over its finished results of the season goes
 * first, in any scoring mode (points too). The times are the ones the calculator hands over
 * (LeagueTieBreakContext::$finishedTimes): one result per week the row shows, dropped weeks too; a missed week, an
 * unfinished result or one without a time is left out. An even count = the mean of the two middle times (compared as
 * their sum, no rounding). A team without any time goes after.
 */
final readonly class MedianTimeTieBreak implements LeagueTieBreak
{
    use LeagueRuleBasics;

    public const string KEY = 'median_time';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.tie_breaks.median_time';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.tie_breaks.median_time.explain');
    }

    public function compare(LeagueRow $a, LeagueRow $b, LeagueTieBreakContext $context, array $params): int
    {
        $aMedian = self::doubleMedian($context->finishedTimes[$a->entrantId] ?? []);
        $bMedian = self::doubleMedian($context->finishedTimes[$b->entrantId] ?? []);

        return match (true) {
            $aMedian === $bMedian => 0,
            $aMedian === null => 1,
            $bMedian === null => -1,
            default => $aMedian <=> $bMedian,
        };
    }

    /**
     * Twice the median, so an even count's mean of the two middle times stays a whole number.
     *
     * @param list<int> $times
     */
    public static function doubleMedian(array $times): null|int
    {
        if ($times === []) {
            return null;
        }

        sort($times);
        $count = count($times);
        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? 2 * $times[$middle] : $times[$middle - 1] + $times[$middle];
    }
}
