<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Roster;

/**
 * What one file of a roster upload is - every export format says which: at most one file of each role per upload.
 */
enum RosterFileRole: string
{
    /** One row per ticket: the ticket's title (night + division) and its buyer */
    case Tickets = 'tickets';
    /** One row per order: the buyer's name, no title */
    case Orders = 'orders';
    /** One row per answered form: the captain, the team name, maybe a partner */
    case Questionnaire = 'questionnaire';
    /**
     * One row per team, no order number: the ticket type, the captain, the e-mail and the team name - a whole roster in
     * one file, never joined with another (RosterJoin numbers its rows - RosterJoin::listTicket())
     */
    case ParticipantList = 'participant_list';
}
