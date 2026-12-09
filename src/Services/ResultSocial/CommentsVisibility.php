<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;

/**
 * Comments on results for one player: the flag (CommentsFeature) AND the player's own opt-out ("Hide comments",
 * `player.comments_opted_out`) - docs/features/home-feed/phase-4-comments.md "The decision points". Opted out, the feature does
 * not exist for the player: no UI anywhere, no bell row, no push; and their own results take no new comments from
 * others (sqlOwnersAccept()). What others gave before stays visible to others (D-optout-reach, narrow reading).
 * The viewer's flag rides on PlayerProfile (no statement). Holds no state (worker mode safe).
 */
readonly final class CommentsVisibility
{
    public function __construct(
        private CommentsFeature $feature,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * The session: the flag visible and the signed-in viewer not opted out; a guest = the flag
     */
    public function forViewer(): bool
    {
        if ($this->feature->isVisible() === false) {
            return false;
        }

        return ($this->retrieveLoggedUserProfile->getProfile()->commentsOptedOut ?? false) === false;
    }

    /**
     * A player without a session (a notification's receiver, a writer's check): the flag on for them and not opted out
     */
    public function forReceiver(Player $player): bool
    {
        return $this->feature->isOnFor($player->isAdmin) && $player->commentsOptedOut === false;
    }

    /**
     * SQL: no registered owner of the result (the tracker or a pair/team member) opted out - "the result takes new
     * comments". Used inside the statements that already read the result (`$pstAlias` = its puzzle_solving_time alias).
     */
    public static function sqlOwnersAccept(string $pstAlias): string
    {
        return OwnersOptOut::sqlNoOwnerOptedOut($pstAlias, 'comments_opted_out');
    }
}
