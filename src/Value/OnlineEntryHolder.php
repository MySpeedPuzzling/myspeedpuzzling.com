<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;

/**
 * Which round entry row holds the online entry a person's phone works on (docs/features/online-competitions/
 * join-link.md §3.3) - the one rule for every reader of `online_entry` by its row:
 * - a solo round: the person's own row;
 * - a pair/team round: the row set as the team's captain (CompetitionTeam::onlineEntryRow()) - whatever has become of
 *   that row since (its person taken out of the team, waitlisted…): the team's evidence stays on it, every member's
 *   link opens the team's one online entry, one device at a time (OnlineEntry::$activeDeviceId);
 * - a member row of a pair/team round in no team (taken out of it) holds nothing - the person is not entered there.
 *
 * Before a team has a captain (or while its captain left without anything recorded on their row), awaitsCaptain() is
 * true: the first member whose phone writes becomes it (ClaimOnlineTeamCaptain, under the event's participants lock); the
 * page meanwhile shows the member's own row (nothing recorded yet).
 */
final class OnlineEntryHolder
{
    public static function rowOf(CompetitionParticipantRound $memberRound): null|CompetitionParticipantRound
    {
        if ($memberRound->round->category === RoundCategory::Solo) {
            return $memberRound;
        }

        return $memberRound->team?->onlineEntryRow();
    }

    public static function teamOf(CompetitionParticipantRound $memberRound): null|CompetitionTeam
    {
        return $memberRound->round->category === RoundCategory::Solo ? null : $memberRound->team;
    }

    /**
     * A member of a team that needs a captain - their phone's first write claims it
     *
     * @param bool $captainHoldsAnEntry an online entry exists on the captain's row (CompetitionTeam::needsOnlineCaptain())
     */
    public static function awaitsCaptain(CompetitionParticipantRound $memberRound, bool $captainHoldsAnEntry): bool
    {
        $team = self::teamOf($memberRound);

        return $team !== null && $team->needsOnlineCaptain($captainHoldsAnEntry);
    }
}
