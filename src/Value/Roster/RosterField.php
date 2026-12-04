<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Roster;

/**
 * What the roster import reads from a ticketing export - the whole whitelist: every other column of an export (phone,
 * address, payment, check-in status, …) is dropped as the file is read and never reaches the stash, the plan, a flash,
 * a log or the database (docs/features/leagues/roster-import.md).
 */
enum RosterField: string
{
    /** The order number the files are joined on - the team's ticket (league_entrant_ticket, competition_participant.external_id) */
    case OrderNumber = 'order_number';
    /** The ticket's title - night + division ("Monday Night - Competitive") */
    case Title = 'title';
    /** The buyer of a tickets export - the captain when no questionnaire names one */
    case BuyerName = 'buyer_name';
    case FirstName = 'first_name';
    case LastName = 'last_name';
    /** The captain's address from the questionnaire - an order's buyer address is never read */
    case Email = 'email';
    /** The questionnaire's team question */
    case TeamName = 'team_name';
    /** An optional partner column ("Member 2", "Partner name") - partners often arrive later */
    case PartnerName = 'partner_name';
}
