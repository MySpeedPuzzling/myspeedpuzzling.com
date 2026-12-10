<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotAvailable;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Value\OnlineJoinWindow;
use SpeedPuzzling\Web\Value\OnlineTimingAvailability;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The join link switched on (docs/features/online-competitions/join-link.md §3.4, EnableOnlineJoin): idempotent - a link
 * that exists stays, rounds already offered stay as they are. Only an online event with at least one round using online
 * timing has a join link; everything is checked before anything changes.
 */
#[AsMessageHandler]
readonly final class EnableOnlineJoinHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws OnlineTimingNotAvailable
     * @throws OnlineRoundNotFound no round of the event uses online timing
     */
    public function __invoke(EnableOnlineJoin $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);

        if (EventIsOnline::of($competition) === false) {
            throw new OnlineTimingNotAvailable(OnlineTimingAvailability::InPersonEvent);
        }

        $onlineRounds = $this->onlineRoundRepository->ofCompetition($message->competitionId);

        if ($onlineRounds === []) {
            throw new OnlineRoundNotFound();
        }

        $now = $this->clock->now();

        // Already on: nothing changes (a resent switch-on), the organiser's per-round choices stay
        if ($competition->onlineJoinToken !== null) {
            return;
        }

        $competition->assignOnlineJoinToken(OnlineToken::generate(), $now);

        foreach ($onlineRounds as $onlineRound) {
            if ($onlineRound->joinOpen) {
                return;
            }
        }

        // The first switch-on: every round people can still join is offered - the organiser narrows it per round
        foreach ($onlineRounds as $onlineRound) {
            if (OnlineJoinWindow::clockAllows($onlineRound, $now)) {
                $onlineRound->changeJoining(true, $onlineRound->joinCloses);
            }
        }
    }
}
