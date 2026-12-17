<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * Why a line of points waits for the organiser in "Who is who?" - it counts for nobody meanwhile.
 */
enum RankingWait: string
{
    // Two people of the ranking carry this name
    case SharedName = 'shared_name';
    case OtherCountry = 'other_country';
    case OtherContact = 'other_contact';
    // "Anna" alone says too little
    case FirstNameOnly = 'first_name_only';
    // "Vale Robin" where Robin Vale is known
    case OtherOrder = 'other_order';
}
