<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Who wrote a league link.
 */
enum LeagueLinkVia: string
{
    case Organiser = 'organiser';
    case Import = 'import';
    case Api = 'api';
    case Suggestion = 'suggestion';
}
