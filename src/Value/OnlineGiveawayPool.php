<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who can win a giveaway (docs/features/online-competitions/venue-parts.md §6 "Steps" 2) - the people of the event's
 * list (going: not removed, not waiting on a waitlist), never its hosts, each once; OnlineGiveawayPoolRule is the one
 * rule:
 * - `came` (default): checked in at the venue, or their phone took part in an online round of the event (an
 *   `online_entry` of their entry - for a pair/team: of the team's entry);
 * - `finished`: an official finished time in a round of the event (theirs or their pair's/team's);
 * - `unofficial`: `finished`, or an accepted unofficial result of theirs (part H, venue-parts.md §5 - a time sent after
 *   the live round; only a sender on the list: the result names their participant row);
 * - `listed`: everybody on the list.
 */
enum OnlineGiveawayPool: string
{
    case Came = 'came';
    case Finished = 'finished';
    case Unofficial = 'unofficial';
    case Listed = 'listed';
}
