<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why somebody of a pair/team is not carried to another round (CopyRoundPeople) - nothing is ever guessed, every case
 * that is not clear is left to the organiser. The organiser's text: `participants_sheet_copy.skip.<value>`.
 */
enum RoundPeopleSkipReason: string
{
    /** No pair/team there shares a member or has the name */
    case NotThere = 'not_there';

    /** The members sit in several pairs/teams there, none of them with the pair's/team's name */
    case PeopleApart = 'people_apart';

    /** The name is the only thing to go by and several pairs/teams (here or there) have it */
    case SameName = 'same_name';

    /** Two pairs/teams of the round belong to the same one there */
    case TwoMatch = 'two_match';

    /** The person is in another pair/team there */
    case InAnotherTeam = 'in_another_team';

    /** No free place */
    case Full = 'full';

    /** More people than free places - whom to add is the organiser's choice */
    case NotEnoughPlaces = 'not_enough_places';

    /** The person plays for another team of the league the round counts for - the entry would belong to two teams */
    case OtherLeagueTeam = 'other_league_team';

    /** The participants sheet refused the change or it changed meanwhile */
    case NotSaved = 'not_saved';
}
