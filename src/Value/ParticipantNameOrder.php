<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which word of a participant's name is the last name - `competition.participant_name_order`, NULL = first_last. Only
 * shortening reads it: "Jan Mikeš" (first_last) and "Mikeš Jan" (last_first) are both shown as "Jan M.".
 */
enum ParticipantNameOrder: string
{
    case FirstLast = 'first_last';
    case LastFirst = 'last_first';
}
