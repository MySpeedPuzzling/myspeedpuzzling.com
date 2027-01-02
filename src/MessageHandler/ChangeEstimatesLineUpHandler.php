<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CanNotChooseEstimatesPeople;
use SpeedPuzzling\Web\Exceptions\NotAMemberOfPuzzlingTeam;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzlingTeamNotFound;
use SpeedPuzzling\Web\Message\ChangeEstimatesLineUp;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzlingTeamRepository;
use SpeedPuzzling\Web\Services\Insights\ViewerLineUps;
use SpeedPuzzling\Web\Value\EstimatesLineUpPeople;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Validates before it changes anything (a refused message never leaves a half-changed player in the entity manager):
 * the team must exist and contain the player. A member blocked either way is not checked here - the profile row's
 * reader falls back to Solo for such a line-up (GetPlayerProfile::sqlEstimatesLineUpOf()), whatever was stored.
 * Chosen people are checked as the puzzle page checks them: every one must be somebody "Choose people…" offers.
 */
#[AsMessageHandler]
readonly final class ChangeEstimatesLineUpHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzlingTeamRepository $puzzlingTeamRepository,
        private GetPlayerProfile $getPlayerProfile,
        private ViewerLineUps $viewerLineUps,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzlingTeamNotFound
     * @throws NotAMemberOfPuzzlingTeam
     * @throws CanNotChooseEstimatesPeople
     */
    public function __invoke(ChangeEstimatesLineUp $message): void
    {
        $team = null;
        $teamId = $message->teamId;

        if ($message->codes !== []) {
            $lineUp = $this->viewerLineUps->newLineUp($this->getPlayerProfile->byId($message->playerId), $message->codes)
                ?? throw new CanNotChooseEstimatesPeople();
            $people = $lineUp->isNew() ? EstimatesLineUpPeople::of($message->playerId, $lineUp->playerIds) : null;

            if ($people !== null) {
                $this->playerRepository->get($message->playerId)->chooseEstimatesLineUpPeople($people, $this->clock->now());

                return;
            }

            $teamId = $lineUp->teamId;
        }

        if ($teamId !== null) {
            $team = $this->puzzlingTeamRepository->get($teamId);

            if ($this->puzzlingTeamRepository->isMember($team, $message->playerId) === false) {
                throw new NotAMemberOfPuzzlingTeam();
            }
        }

        $player = $this->playerRepository->get($message->playerId);
        $player->changeEstimatesLineUp($team, $this->clock->now());
    }
}
