<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\NotAMemberOfPuzzlingTeam;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzlingTeamNotFound;
use SpeedPuzzling\Web\Message\ChangeEstimatesLineUp;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzlingTeamRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Validates before it changes anything (a refused message never leaves a half-changed player in the entity manager):
 * the team must exist and contain the player. A member blocked either way is not checked here - the profile row's
 * reader falls back to Solo for such a line-up (GetPlayerProfile::sqlEstimatesLineUpOf()), whatever was stored.
 */
#[AsMessageHandler]
readonly final class ChangeEstimatesLineUpHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzlingTeamRepository $puzzlingTeamRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzlingTeamNotFound
     * @throws NotAMemberOfPuzzlingTeam
     */
    public function __invoke(ChangeEstimatesLineUp $message): void
    {
        $team = null;

        if ($message->teamId !== null) {
            $team = $this->puzzlingTeamRepository->get($message->teamId);

            if ($this->puzzlingTeamRepository->isMember($team, $message->playerId) === false) {
                throw new NotAMemberOfPuzzlingTeam();
            }
        }

        $player = $this->playerRepository->get($message->playerId);
        $player->changeEstimatesLineUp($team, $this->clock->now());
    }
}
