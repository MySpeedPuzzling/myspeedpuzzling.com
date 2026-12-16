<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Why a partner who is not linked yet is left out of "Link N partners to their teams" (LinkLeaguePartners) - named on
 * the teams page (`league_link.partners.<value>`) and by the internal API.
 */
enum LeaguePartnerLeftOut: string
{
    /** "Not this team" was said for the pair */
    case Refused = 'refused';

    /** Played with linked people of several teams */
    case TwoTeams = 'two_teams';

    /** The pair would have more than two people - a stand-in, or a changed partner: the organiser decides one by one */
    case PairFull = 'pair_full';

    /** Of an event the viewer does not manage - never named */
    case OtherEvent = 'other_event';
}
