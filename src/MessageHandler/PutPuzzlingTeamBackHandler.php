<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\NotAMemberOfPuzzlingTeam;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\PutPuzzlingTeamBack;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzlingTeamRepository;
use SpeedPuzzling\Web\Value\PuzzlingTeamMemberAsItWas;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The same team with its id, name and people, and nobody is told: it is no new name (docs/features/undo.md "Requests, pairs and
 * listings"). The same people put together again since = their team is there already.
 */
#[AsMessageHandler]
readonly final class PutPuzzlingTeamBackHandler
{
    public function __construct(
        private PuzzlingTeamRepository $puzzlingTeamRepository,
        private PlayerRepository $playerRepository,
    ) {
    }

    /**
     * @throws NotAMemberOfPuzzlingTeam
     * @throws CanNotBePutBack somebody's account is gone
     */
    public function __invoke(PutPuzzlingTeamBack $message): void
    {
        $was = $message->team;

        if ($was->hasMember($message->playerId) === false) {
            throw new NotAMemberOfPuzzlingTeam();
        }

        if ($this->puzzlingTeamRepository->hasTeamOf($was->compositionKey)) {
            return;
        }

        $players = [];

        foreach (array_filter(array_map(static fn (PuzzlingTeamMemberAsItWas $member): null|string => $member->playerId, $was->members)) as $playerId) {
            try {
                $players[$playerId] = $this->playerRepository->get($playerId);
            } catch (PlayerNotFound) {
                throw new CanNotBePutBack();
            }
        }

        // Who named it, prepared it or archived it is one of its people, or has left it since
        $this->puzzlingTeamRepository->putBack($was, $players);
    }
}
