<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\UnfinishedResults;

use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\CountRoundFinishedTimesOverLimit;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;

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
 * The handlers lock the round first (lockUnknownLimit()) and fill after the result is persisted - a refused save never
 * reaches it. Only a limit the player typed in this save fills (the form's or the API's, never one a result kept).
 */
readonly final class RoundTimeLimitFromResult
{
    // Fewer finished times say nothing about a typo (one finisher over the limit is just over it)
    public const int GUARD_MIN_FINISHED = 3;

    public function __construct(
        private CountRoundFinishedTimesOverLimit $countRoundFinishedTimesOverLimit,
        private CompetitionRoundRepository $competitionRoundRepository,
        private UnfinishedResultsFollowRoundLimit $unfinishedResultsFollowRoundLimit,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Before the handler decides which limit the result is recorded under: the round as it is now, locked until the save
     * commits - two players typing at once, or an organiser saving the round meanwhile, are decided one after the other
     * (`FOR NO KEY UPDATE`: other players' saves of times in the round never wait for it). Taken before the limit is
     * decided and checked - the handlers' order (decide, check, then photos and the entity) keeps a refused save from
     * leaving anything behind, so it cannot move after the photo work.
     * A round that has a limit by now gives the result that one (the typed value is ignored then).
     */
    public function lockUnknownLimit(CompetitionRound $round): void
    {
        if ($round->minutesLimit === null) {
            $this->competitionRoundRepository->lockForChange($round);
        }
    }

    /**
     * After the result is persisted - the round must have been locked by lockUnknownLimit() first.
     *
     * @return bool whether the round took the limit
     */
    public function fill(CompetitionRound $round, int $minutesLimit, Player $player, DateTimeImmutable $at, null|string $timeId = null): bool
    {
        if ($round->minutesLimit !== null) {
            return false;
        }

        $counts = $this->countRoundFinishedTimesOverLimit->forRound($round, $minutesLimit, $timeId);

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
