<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Exceptions\SuspiciousTimeCaseNotFound;

/**
 * Who sees whose time in the time verification queue (docs/features/suspicious-time-review.md, "Private profiles"):
 * a time tracked by a player with a private profile is for **admins only** - a moderator neither sees nor decides it
 * anywhere (the tabs, puzzle and import cards, a case opened by its id, the decision log, the counts, every decide
 * handler). A private member of a pair/team somebody else tracked stays a moderator's case, the member shown only as
 * "Private player" (Jan, 2026-12-06; until then moderators saw a private player's queued times).
 *
 * The one place reading the raw `player.is_private` for it: the rule is about the reviewer's role, not about a
 * viewer's allow list (PrivateProfileAccess).
 */
final class TimeVerificationPrivacy
{
    public const string PRIVATE_MEMBER = 'Private player';

    /**
     * A condition true when the reviewer may see a time of this tracker - `TRUE` for an admin. $trackerIdSql is the
     * SQL of the tracker's player id (a time without a tracker is shown).
     */
    public static function sqlTrackerShown(bool $isAdmin, string $trackerIdSql): string
    {
        if ($isAdmin) {
            return 'TRUE';
        }

        return "NOT EXISTS (SELECT 1 FROM player private_tracker WHERE private_tracker.id = {$trackerIdSql} AND private_tracker.is_private = true)";
    }

    /**
     * A pair/team member as the reviewer may read them: a private one is masked for a moderator.
     */
    public static function sqlMemberName(bool $isAdmin, string $playerAlias, string $guestNameSql): string
    {
        $name = "COALESCE({$playerAlias}.name, '#' || UPPER({$playerAlias}.code), {$guestNameSql})";

        if ($isAdmin) {
            return $name;
        }

        return "CASE WHEN {$playerAlias}.is_private = true THEN '" . self::PRIVATE_MEMBER . "' ELSE {$name} END";
    }

    public static function isShownTo(Player $reviewer, PuzzleSolvingTime $time): bool
    {
        return $reviewer->isAdmin || $time->player?->isPrivate !== true;
    }

    /**
     * Every decide handler of the queue calls it: a moderator's decision about a private player's time is refused as
     * if the case did not exist - they never saw it.
     *
     * @throws SuspiciousTimeCaseNotFound
     */
    public static function assertShownTo(Player $reviewer, PuzzleSolvingTime $time): void
    {
        if (self::isShownTo($reviewer, $time) === false) {
            throw new SuspiciousTimeCaseNotFound();
        }
    }
}
