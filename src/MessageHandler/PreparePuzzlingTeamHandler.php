<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\CanNotPreparePuzzlingTeam;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\PreparePuzzlingTeam;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PrivateProfileViewerRepository;
use SpeedPuzzling\Web\Repository\PuzzlingTeamRepository;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Services\PuzzlingTeamResolver;
use SpeedPuzzling\Web\Value\PuzzlersGroup;
use SpeedPuzzling\Web\Value\TeamComposition;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A pair/team put together ahead is only for people the player may see: nobody private to them and nobody they blocked
 * (docs/features/pairs-and-teams/README.md). One that has results together is found and named as ever. Somebody who blocked
 * the PLAYER - or an admin's block - is no reason to refuse: the refusal would give the block away, and no reader gives
 * such a pair a time (GetViewerLineUps).
 */
#[AsMessageHandler]
readonly final class PreparePuzzlingTeamHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzlersGrouping $puzzlersGrouping,
        private PuzzlingTeamResolver $puzzlingTeamResolver,
        private PuzzlingTeamRepository $puzzlingTeamRepository,
        private PrivateProfileViewerRepository $privateProfileViewerRepository,
        private GetUserBlocks $getUserBlocks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws CanNotAssembleEmptyGroup
     * @throws CanNotPreparePuzzlingTeam
     */
    public function __invoke(PreparePuzzlingTeam $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $group = $this->puzzlersGrouping->assembleGroup($player, $message->groupPlayers);

        if ($group === null) {
            throw new CanNotAssembleEmptyGroup();
        }

        if ($this->hasSomebodyOutOfReach($player, $group) && $this->haveSolvedTogether($group) === false) {
            throw new CanNotPreparePuzzlingTeam();
        }

        // The same people are the same team: preparing one that exists finds it, and at most names it
        $team = $this->puzzlingTeamResolver->resolve($group, preparedByPlayerId: $message->playerId);
        assert($team !== null);

        $team->nameIfUnnamed($player, $message->name, $this->clock->now());
    }
    private function hasSomebodyOutOfReach(Player $player, PuzzlersGroup $group): bool
    {
        foreach ($group->puzzlers as $puzzler) {
            if ($puzzler->playerId === null || $puzzler->playerId === $player->id->toString()) {
                continue;
            }

            if ($puzzler->isPrivate ? $this->maySee($player, $puzzler->playerId) === false : $this->getUserBlocks->hasBlockedThemselves($player->id->toString(), $puzzler->playerId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * PrivateProfileAccess's rule for an explicit player: on the allow list, and no block either way
     */
    private function maySee(Player $player, string $privatePlayerId): bool
    {
        $owner = $this->playerRepository->get($privatePlayerId);

        return $this->privateProfileViewerRepository->findByOwnerAndViewer($owner, $player) !== null
            && $this->getUserBlocks->blockedEitherWay($player->id->toString(), [$privatePlayerId]) === [];
    }

    private function haveSolvedTogether(PuzzlersGroup $group): bool
    {
        $team = $this->puzzlingTeamRepository->findByCompositionKey(TeamComposition::fromGroup($group)->key);

        return $team !== null && $this->puzzlingTeamRepository->hasResults($team);
    }
}
