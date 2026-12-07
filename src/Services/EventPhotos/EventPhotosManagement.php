<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventPhotos;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;

/**
 * The checks every event photos action of the team repeats in its handler (docs/features/galleries.md D11): the player
 * is the event's team (organisers, maintainers, the series' / organization's team - CompetitionEditVoter's rule;
 * referees are not) or an admin; a result is one of this event's.
 */
readonly final class EventPhotosManagement
{
    public function __construct(
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    /**
     * @throws EventPhotosNotManageable
     */
    public function assertManages(Player $player, Competition $competition): void
    {
        if ($player->isAdmin) {
            return;
        }

        if ($this->getCompetitionPermissions->forPlayer($player->id->toString())->canEditCompetition($competition->id->toString()) === false) {
            throw new EventPhotosNotManageable();
        }
    }

    /**
     * @throws PuzzleSolvingTimeNotFound
     */
    public function assertResultOf(PuzzleSolvingTime $result, Competition $competition): void
    {
        if ($result->competition === null || $result->competition->id->equals($competition->id) === false) {
            throw new PuzzleSolvingTimeNotFound();
        }
    }
}
