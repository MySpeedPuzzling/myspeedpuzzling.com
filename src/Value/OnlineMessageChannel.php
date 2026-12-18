<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who an online message is for (docs/features/online-competitions/venue-parts.md §2 "Data, messages, files"): a puzzler's
 * message to the event's hosts, or a host's message to everybody in the round. One table for parts D and F - the lounge
 * and its tables add their channels.
 */
enum OnlineMessageChannel: string
{
    case ToHosts = 'to_hosts';
    case ToAll = 'to_all';
}
