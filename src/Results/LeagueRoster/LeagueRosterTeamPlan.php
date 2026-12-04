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
    /** No venue, no division or no night chosen yet, or an order whose teams swapped names - left out until chosen */
    public const string NEEDS_CHOICE = 'needs_choice';
    /** The league would refuse it (UpsertLeagueEntrantsHandler's rules, checked here) - left out, `refusal` says why */
    public const string REFUSED = 'refused';

    /** Reasons of REFUSED (league_roster.refused.*) */
    public const string NO_NAME = 'no_name';
    public const string NAME_TOO_LONG = 'name_too_long';
    public const string TICKET_TOO_LONG = 'ticket_too_long';
    public const string TOO_MANY_TEAMS = 'too_many_teams';
    public const string CAPTAIN_TWICE = 'captain_twice';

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
        /** REFUSED: why (one of the reason constants) */
        public null|string $refusal = null,
        /** Its order has several tickets and a known one changed its name - the organiser confirms the order's teams */
        public bool $orderToConfirm = false,
        /** The place of $eventId it plays at, when the event holds several (its venue = LeagueRosterTargets::venueKey()) */
        public null|string $place = null,
        /** A late sign-up (a new team of a league that had teams): entered only from this week on - its nights not over yet */
        public null|int $joinsFromWeek = null,
        /** A late sign-up whose venue has no night left that is not over: added to the league, entered at no night */
        public bool $joinsNoNight = false,
    ) {
    }

    public function isImported(): bool
    {
        return $this->status === self::NEW || $this->status === self::KNOWN;
    }
}
