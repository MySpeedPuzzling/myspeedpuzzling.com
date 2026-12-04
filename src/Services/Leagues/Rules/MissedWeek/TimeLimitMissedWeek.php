<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\MissedWeek;

use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleBasics;
use SpeedPuzzling\Web\Value\StandingScoreStatus;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * `time_limit` (J13's unfinished rule applied to an absence): a missed week scores like a puzzle not started - the
 * time limit of the week's round (the largest among its regular rounds of the division) + the penalty for every piece
 * of it (plan §3.2.6, #22; a pick round: its K largest puzzles). A week without a time limit gives nothing.
 */
final readonly class TimeLimitMissedWeek implements LeagueMissedWeekRule
{
    use LeagueRuleBasics;

    public const string KEY = 'time_limit';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.missed_week.time_limit';
    }

    public function paramsSchema(): array
    {
        return [];
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.missed_week.time_limit.explain');
    }

    public function missedScore(array $weekField, null|LeagueWeekLimit $limit, array $params): null|StandingRoundScore
    {
        if ($limit === null || $limit->minutesLimit === null) {
            return null;
        }

        $time = $limit->minutesLimit * 60;
        $pieces = $limit->piecesCount ?? 0;
        $penalty = $limit->penaltySecondsPerPiece * $pieces;

        return new StandingRoundScore(
            roundId: '',
            status: StandingScoreStatus::NoShow,
            scoreSeconds: $time + $penalty,
            timeSeconds: $time,
            missingPieces: $pieces,
            penaltySeconds: $penalty,
        );
    }
}
