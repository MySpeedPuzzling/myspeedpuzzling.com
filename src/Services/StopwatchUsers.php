<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Value\StopwatchKind;

/**
 * "May this player use this stopwatch?": tap on it, name it, say which puzzle it is, save its result. Its owner, and with one clock on
 * several phones everybody who joined. Setting it back and deleting it is the owner's alone (Stopwatch::isOwnedBy(), in doubt that one).
 * The read side's same question: GetStopwatch::usedBy()
 */
readonly final class StopwatchUsers
{
    public function __construct(
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private GetUserBlocks $getUserBlocks,
    ) {
    }

    /**
     * Nothing is read for the owner: a tap on their own stopwatch never waits for a question about other people
     */
    public function isUsedBy(Stopwatch $stopwatch, Player $player): bool
    {
        if ($stopwatch->isOwnedBy($player)) {
            return true;
        }

        return $stopwatch->kind === StopwatchKind::Together
            && $this->stopwatchPersonRepository->ofPlayerAlsoGone($stopwatch, $player)?->isJoined() === true
            && $this->getUserBlocks->blockedEitherWay($player->id->toString(), [$stopwatch->player->id->toString()]) === [];
    }
}
