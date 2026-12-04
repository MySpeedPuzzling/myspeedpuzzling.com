<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueRoster;

use SpeedPuzzling\Web\Value\Roster\RosterTeam;

/**
 * One team of a league roster as the preview shows it and the confirm imports it.
 */
readonly final class LeagueRosterTeamPlan
{
    /** A team the league does not have yet - created */
    public const string NEW = 'new';
    /** A team the league has by this ticket - renamed when the name changed, its division and side filled when empty */
    public const string KNOWN = 'known';
    /** The ticket of a team the organiser removed - skipped, restore the team first */
    public const string REMOVED = 'removed';
    /** No venue, no division or no night chosen yet - left out until chosen */
    public const string NEEDS_CHOICE = 'needs_choice';

    /**
     * @param list<string> $rounds the event's rounds the team is entered in
     */
    public function __construct(
        public RosterTeam $team,
        public string $status,
        public null|string $divisionId,
        public null|string $eventId,
        public null|string $sideId,
        public array $rounds,
        /** The league's current name of a known or removed team */
        public null|string $knownName = null,
    ) {
    }

    public function isImported(): bool
    {
        return $this->status === self::NEW || $this->status === self::KNOWN;
    }
}
