<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The three pages with the people a player lets see something: their private profile, a shared collection, a shared album
 * (templates/people_list/).
 */
enum PeopleList: string
{
    case PrivateProfile = 'private_profile';
    case Collection = 'collection';
    case Gallery = 'gallery';
}
