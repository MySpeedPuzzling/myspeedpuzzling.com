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
}
