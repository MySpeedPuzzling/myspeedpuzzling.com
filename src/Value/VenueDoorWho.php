<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Who can take part" at the online venue's door (VenueDoorPolicy, docs/features/online-competitions/venue.md §3
 * "As built: the door") - what happens to somebody the organiser's list does not have
 */
enum VenueDoorWho: string
{
    // Only the people on the organiser's list: a name nobody has is turned away with a neutral line, no request
    case ListOnly = 'list';
    // The list, and whoever a host lets in: a name nobody has waits for a host
    case ListAndAsked = 'list_and_asked';
    // Anyone with the address: a name nobody has joins at once - only where the event's join link takes people into a
    // solo round now (JoinOnlineRoundHandler, OnlineJoinWindow); otherwise it waits for a host
    case Anyone = 'anyone';
}
