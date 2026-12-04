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
 * `fixed_penalty`: a missed week scores a fixed time (`seconds`, default 2 hours), whatever the week was.
 */
final readonly class FixedPenaltyMissedWeek implements LeagueMissedWeekRule
{
    use LeagueRuleBasics;

    public const string KEY = 'fixed_penalty';
    public const int DEFAULT_SECONDS = 7200;
    public const int SECONDS_MAX = 86399;

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.missed_week.fixed_penalty';
    }

    public function paramsSchema(): array
    {
        return [LeagueRuleParam::seconds('seconds', self::DEFAULT_SECONDS, 1, self::SECONDS_MAX)];
    }

    public function explain(array $params): TranslatableMessage
    {
        $seconds = self::intParam($params, 'seconds', self::DEFAULT_SECONDS);

        return new TranslatableMessage('league.rules.missed_week.fixed_penalty.explain', ['%minutes%' => intdiv($seconds, 60), '%seconds%' => $seconds % 60]);
    }

    public function missedScore(array $weekField, null|LeagueWeekLimit $limit, array $params): StandingRoundScore
    {
        $seconds = self::intParam($params, 'seconds', self::DEFAULT_SECONDS);

        return new StandingRoundScore(roundId: '', status: StandingScoreStatus::NoShow, scoreSeconds: $seconds, timeSeconds: $seconds);
    }
}
