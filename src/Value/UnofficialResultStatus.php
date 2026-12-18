<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where an unofficial result stands (docs/features/online-competitions/venue-parts.md §5): a sent one waits for a host,
 * who accepts or refuses it; a host's own is accepted at once. Only accepted ones are public.
 */
enum UnofficialResultStatus: string
{
    case Waiting = 'waiting';
    case Accepted = 'accepted';
    case Refused = 'refused';
}
