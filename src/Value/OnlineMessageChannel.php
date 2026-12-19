<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who an online message is for (docs/features/online-competitions/venue-parts.md §2 "Data, messages, files", §4 "Chat"):
 * - `to_hosts`: a puzzler's message to the event's hosts;
 * - `to_all`: a host's message to everybody in the round;
 * - `to_one`: a host's reply to one puzzler (`recipient`) - read on the phone with the round's `to_all` messages, by nobody
 *   else (part F, the moderation page's "Reply");
 * - `lounge`: the lounge's chat of an event day (`scope` = the day's hall, LiveVideoScope) - its own `scope_seq` cursor.
 * Tables' chats come with part F3.
 */
enum OnlineMessageChannel: string
{
    case ToHosts = 'to_hosts';
    case ToAll = 'to_all';
    case ToOne = 'to_one';
    case Lounge = 'lounge';
}
