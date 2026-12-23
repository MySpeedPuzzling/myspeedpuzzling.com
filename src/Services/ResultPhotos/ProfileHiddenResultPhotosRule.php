<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPhotos;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Exceptions\NotATeammatesResult;

/**
 * Who may hide a result's photos from their profile (docs/features/result-photos.md "Hide from my profile"): a
 * registered member of its pair/team who did not add it. The one who added it decides with "Show to others"; an
 * imported event result has no photos of its own. And the one SQL condition of what is hidden (sqlHidden()).
 */
readonly final class ProfileHiddenResultPhotosRule
{
    /**
     * Boolean SQL: the photos of `$pstAlias` (a puzzle_solving_time alias) are hidden from the profile of
     * `$playerParameter` (a uuid) - somebody else added the result, and the player hid that one with the eye or all of
     * them ("Show my partners' photos on my profile" off). The people of the result still see them there: a reader adds
     * ResultPhotosVisibility::sqlEditableByViewer(). Every list of a profile that draws a result's photo asks this.
     */
    public static function sqlHidden(string $pstAlias, string $playerParameter = ':playerId'): string
    {
        $player = "CAST({$playerParameter} AS UUID)";

        return "({$pstAlias}.player_id IS DISTINCT FROM {$player} AND ("
            . "EXISTS (SELECT 1 FROM player profile_owner WHERE profile_owner.id = {$player} AND profile_owner.show_partners_photos_on_profile = false)"
            . ' OR EXISTS (SELECT 1 FROM profile_hidden_result_photos hidden'
            . " WHERE hidden.player_id = {$player} AND hidden.puzzle_solving_time_id = {$pstAlias}.id)))";
    }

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
