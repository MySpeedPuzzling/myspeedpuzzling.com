<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * The closed list of the organiser's warnings on a league (CORE produces them, the organiser pages translate them).
 */
enum LeagueWarningKind: string
{
    case Unlinked = 'unlinked';
    case Conflict = 'conflict';
    case PlayedTwice = 'played_twice';
    case WrongDivision = 'wrong_division';
    case DifferentPuzzles = 'different_puzzles';
    case UnfinishedWithoutLimit = 'unfinished_without_limit';
    /** information only: a round of an event outside the league's home is kept and labelled */
    case RoundOutsideHome = 'round_outside_home';
    case RoundNotPublic = 'round_not_public';
    /** a regular night of a counted week is not recorded yet (organiser view): "waiting for <night>" - its teams wait */
    case WaitingForNight = 'waiting_for_night';
    case TeamWithoutPeople = 'team_without_people';
    /** a member of an entry resolves to no team - an organiser note, never public */
    case PartnerNotLinked = 'partner_not_linked';
    /** an entry resolves to a removed team - left out until the team is restored */
    case RemovedTeam = 'removed_team';
    /** a stored rule no strategy takes any more - the table uses the family default (J20) */
    case UnknownRule = 'unknown_rule';
    /** a stored param its strategy does not take (any more), or with an invalid value - dropped, the default used; the strategy stays */
    case RuleParamDropped = 'rule_param_dropped';
    /** the rules were stored by a newer version (`v`) - read as far as understood */
    case RulesNewerVersion = 'rules_newer_version';
    /** divisions from the event: results of a night of several divisions without a division at the event - they count nowhere (per night, `count`) */
    case ResultWithoutDivision = 'result_without_division';
    /** divisions from the event: results whose event division the league maps to no division of the night - they count nowhere (per night, `count`) */
    case EventDivisionNotMapped = 'event_division_not_mapped';
    /** the overall table (moving-divisions.md Part 3) is on, but the league has fewer than 2 divisions - nothing public */
    case OverallNeedsDivisions = 'overall_needs_divisions';
    /** every side is ranked on its own (side-tables.md), but this night is of no side - no side's table counts it */
    case NightWithoutSide = 'night_without_side';
}
