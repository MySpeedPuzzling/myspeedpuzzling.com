<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\UnfinishedResults;

use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\CountRoundFinishedTimesOverLimit;

/**
 * A time limit a player typed while recording an unfinished result becomes the round's - when the round has none yet
 * (docs/features/competitions-management/unfinished-results-plan.md, "Typed time limit", Jan 2026-11-30: "the time limit
 * is the same for everyone in the round"). Then the round's other unfinished results follow it
 * (UnfinishedResultsFollowRoundLimit), and the round records who typed it (the organiser's round edit says so; their
 * save makes it theirs).
 *
 * The typo guard - the one real risk, a wrong limit for everybody: a limit that would put more than half of the round's
 * finished times over it (of at least three) is almost surely mistyped. It is then kept on that one result only (its PPM), the round stays
 * without a limit, and a warning asks a person to look.
 *
 * Called by the handlers after the result is persisted - a refused save never reaches it.
 */
readonly final class RoundTimeLimitFromResult
{
    // Fewer finished times say nothing about a typo (one finisher over the limit is just over it)
    public const int GUARD_MIN_FINISHED = 3;

    public function __construct(
        private CountRoundFinishedTimesOverLimit $countRoundFinishedTimesOverLimit,
        private UnfinishedResultsFollowRoundLimit $unfinishedResultsFollowRoundLimit,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool whether the round took the limit
     */
    public function fill(CompetitionRound $round, int $minutesLimit, Player $player, DateTimeImmutable $at): bool
    {
        if ($round->minutesLimit !== null) {
            return false;
        }

        $counts = $this->countRoundFinishedTimesOverLimit->forRound($round, $minutesLimit);

        if ($counts['finished'] >= self::GUARD_MIN_FINISHED && $counts['over'] * 2 > $counts['finished']) {
            $this->logger->warning('A time limit typed for a round would put most of its finished times over it - kept on the result only.', [
                'round_id' => $round->id->toString(),
                'competition_id' => $round->competition->id->toString(),
                'player_id' => $player->id->toString(),
                'minutes_limit' => $minutesLimit,
                'finished' => $counts['finished'],
                'over' => $counts['over'],
            ]);

            return false;
        }

        if ($round->fillMinutesLimitFromResult($minutesLimit, $player, $at) === false) {
            return false;
        }

        $this->unfinishedResultsFollowRoundLimit->follow($round);

        return true;
    }
}
