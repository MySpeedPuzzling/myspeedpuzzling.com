<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * What one round entry is in a league (LeagueIdentity::resolve(), README "Who is which team"): `outcome` = one of the
 * constants; `entrantId` is set for TEAM (and names the team for WRONG_DIVISION / REMOVED_TEAM); `withSubstitute` only
 * from an explicit substitute link or entry override; `unlinkedParticipantIds` = members that resolve to no team
 * (`partner_not_linked` on a TEAM entry); `conflictEntrantIds` = the teams of a CONFLICT.
 */
readonly final class LeagueEntryResolution
{
    public const string TEAM = 'team';
    // An entry override says "not in this league" - left out, no warning
    public const string NOT_IN_LEAGUE = 'not_in_league';
    // Nobody of it resolves to a team - organiser-only "Not in the league yet"
    public const string UNLINKED = 'unlinked';
    // Its members resolve to two or more teams - left out with a warning
    public const string CONFLICT = 'conflict';
    // Its team's division is not the one(s) its round is mapped to that week - left out with a warning
    public const string WRONG_DIVISION = 'wrong_division';
    // Its team was removed (a tombstone) - left out with a warning until restored
    public const string REMOVED_TEAM = 'removed_team';

    /**
     * @param list<string> $unlinkedParticipantIds
     * @param list<string> $conflictEntrantIds
     */
    public function __construct(
        public string $outcome,
        public null|string $entrantId = null,
        public bool $withSubstitute = false,
        public null|string $weekId = null,
        public array $unlinkedParticipantIds = [],
        public array $conflictEntrantIds = [],
    ) {
    }
}
