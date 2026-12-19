<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where the logo an event or a series shows comes from (EventLogo): its own, its series' or its organization's
 */
enum EventLogoSource: string
{
    case Own = 'own';
    case Series = 'series';
    case Organization = 'organization';
}
