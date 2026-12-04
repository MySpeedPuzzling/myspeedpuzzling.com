<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\MissedWeek;

use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\StandingScoreStatus;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `worst_of_week`: a missed week scores the worst score of the week's field in the division (+ `extraSeconds`) - a
 * team never gains by staying at home. A week where nobody has a score gives nothing.
 */
final readonly class WorstOfWeekMissedWeek implements LeagueMissedWeekRule
{
    use LeagueRuleBasics;

    public const string KEY = 'worst_of_week';
    public const int EXTRA_MAX = 3600;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.missed_week.worst_of_week';
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::seconds('extraSeconds', 0, 0, self::EXTRA_MAX)];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.missed_week.worst_of_week.explain');
    }

    public function missedScore(array $weekField, null|LeagueWeekLimit $limit, array $params): null|StandingRoundScore
    {
        $worst = null;

        foreach ($weekField as $score) {
            if ($score->scoreSeconds !== null && ($worst === null || $score->scoreSeconds > $worst->scoreSeconds)) {
                $worst = $score;
            }
        }

        if ($worst === null || $worst->scoreSeconds === null) {
            return null;
        }

        $extra = self::intParam($params, 'extraSeconds', 0);

        return new StandingRoundScore(
            roundId: $worst->roundId,
            status: StandingScoreStatus::NoShow,
            scoreSeconds: $worst->scoreSeconds + $extra,
            timeSeconds: $worst->scoreSeconds + $extra,
        );
    }
}
