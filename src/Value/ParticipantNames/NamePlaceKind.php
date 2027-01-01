<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\ParticipantNames;

/**
 * Where a person's name can be stored (docs/features/competitions-management/hidden-names.md "Deleting a name") - one kind
 * per way of deleting it (StoredNames). A new column holding a name of somebody at an event gets its kind here
 * and is seeded in DeletePersonNameEverywhereTest, which reads the whole database for a deleted name.
 */
enum NamePlaceKind: string
{
    case Participant = 'participant';
    case Team = 'team';
    case PartnerOnResults = 'partner';
    case ImportedResult = 'imported_result';
    case UnofficialResult = 'unofficial_result';
    case Ranking = 'ranking';
    case LeagueEntrant = 'league_entrant';
    case GuestRegistration = 'guest_registration';
    case NamedInGuestRegistration = 'named_in_guest_registration';
    case NamedAtRegistration = 'named_at_registration';
    case AskedForInTeam = 'asked_for_in_team';
    case WaitingTeam = 'waiting_team';
    case CheckIn = 'check_in';
    case AdvanceRequest = 'advance_request';
    case TableSpot = 'table_spot';
    case GuestLinkRequest = 'guest_link_request';
    case Stopwatch = 'stopwatch';
    case PuzzleChess = 'puzzle_chess';
    case ChampionshipList = 'championship_list';
}
