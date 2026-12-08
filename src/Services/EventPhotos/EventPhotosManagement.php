<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventPhotos;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\EventPhoto;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Value\EventPhotoKind;

/**
 * The checks every event photos action of the team repeats in its handler (docs/features/galleries.md D11): the player
 * is the event's team (organisers, maintainers, the series' / organization's team - CompetitionEditVoter's rule;
 * referees are not) or an admin; a result is one of this event's.
 */
readonly final class EventPhotosManagement
{
    public function __construct(
        private GetCompetitionPermissions $getCompetitionPermissions,
        private EventPhotoRepository $eventPhotoRepository,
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

    /**
     * A Community photo of this event that is still there for the team (not removed by its uploader while a report
     * waits) - else not found
     *
     * @throws EventPhotoNotFound
     */
    public function communityPhotoOf(string $photoId, string $competitionId): EventPhoto
    {
        $photo = $this->eventPhotoRepository->get($photoId);

        if (
            $photo->kind !== EventPhotoKind::Community
            || $photo->removedByUploaderAt !== null
            || strtolower($photo->competition->id->toString()) !== strtolower($competitionId)
        ) {
            throw new EventPhotoNotFound();
        }

        return $photo;
    }
}
