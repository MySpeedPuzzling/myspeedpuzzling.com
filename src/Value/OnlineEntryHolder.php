<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;

/**
 * Which round entry row holds the online entry a person's phone works on (docs/features/online-competitions/
 * join-link.md §3.3) - the one rule for every reader of `online_entry` by its row:
 * - a solo round: the person's own row;
 * - a pair/team round: the team's captain's member row (CompetitionTeam::onlineCaptain()) - every member's link opens
 *   the team's one online entry, one device at a time (OnlineEntry::$activeDeviceId);
 * - a member row of a pair/team round in no team (taken out of it) holds nothing - the person is not entered there.
 *
 * Before a team has a captain, rowOf() is null and awaitsCaptain() true: the first member whose phone makes contact
 * becomes it (ClaimOnlineTeamCaptain, under the event's participants lock); the page meanwhile shows the member's own
 * row (nothing recorded yet).
 */
final class OnlineEntryHolder
{
    public static function rowOf(CompetitionParticipantRound $memberRound): null|CompetitionParticipantRound
    {
        if ($memberRound->round->category === RoundCategory::Solo) {
            return $memberRound;
        }

        return $memberRound->team?->onlineCaptain();
    }

    public static function teamOf(CompetitionParticipantRound $memberRound): null|CompetitionTeam
    {
        return $memberRound->round->category === RoundCategory::Solo ? null : $memberRound->team;
    }

    /**
     * A member of a team that has no (valid) captain yet - their phone's first contact claims it
     */
    public static function awaitsCaptain(CompetitionParticipantRound $memberRound): bool
    {
        $team = self::teamOf($memberRound);

        return $team !== null && $team->onlineCaptain() === null;
    }
}
