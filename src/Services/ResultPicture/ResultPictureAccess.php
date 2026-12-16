<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPicture;

use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who may open the picture editor of a result: the people of the result, like the share sheet. Everybody else gets a 404 -
 * also for a result that does not exist, so nothing tells the two apart.
 */
readonly final class ResultPictureAccess
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
    ) {
    }

    /**
     * @return array{SolvedPuzzleDetail, PlayerProfile}
     *
     * @throws NotFoundHttpException
     */
    public function require(string $timeId): array
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            throw new NotFoundHttpException();
        }

        try {
            $result = $this->getPlayerSolvedPuzzles->byTimeId($timeId);
        } catch (PuzzleSolvingTimeNotFound) {
            throw new NotFoundHttpException();
        }

        if ($result->isOwnedBy($viewer->playerId) === false) {
            throw new NotFoundHttpException();
        }

        return [$result, $viewer];
    }
}
