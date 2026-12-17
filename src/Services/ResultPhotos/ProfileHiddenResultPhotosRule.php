<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPhotos;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Exceptions\NotATeammatesResult;

/**
 * Who may hide a result's photos from their profile (docs/features/result-photos.md "Hide from my profile"): a
 * registered member of its pair/team who did not add it. The one who added it decides with "Show to others"; an
 * imported event result has no photos of its own.
 */
readonly final class ProfileHiddenResultPhotosRule
{
    /**
     * @throws NotATeammatesResult
     */
    public static function assertMayHide(Player $player, PuzzleSolvingTime $result): void
    {
        if ($result->isImportedFromEvent() || $result->player?->id->equals($player->id) === true) {
            throw new NotATeammatesResult();
        }

        foreach ($result->team->puzzlers ?? [] as $puzzler) {
            if ($puzzler->playerId === $player->id->toString()) {
                return;
            }
        }

        throw new NotATeammatesResult();
    }
}
