<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who put an unofficial result in (venue-parts.md §5): a host on the results desk, or the absent person themselves
 * ("Send your time" on the venue's page)
 */
enum UnofficialResultSource: string
{
    case Host = 'host';
    case Sent = 'sent';
}
