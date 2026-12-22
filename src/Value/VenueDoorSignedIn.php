<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Signed-in people not on my list" at the online venue's door (VenueDoorPolicy, docs/features/online-competitions/
 * venue.md §3 "As built: signed-in people not on the list") - what happens to a MySpeedPuzzling account linked to nobody
 * of the event. Guests without an account follow "Who can take part" (VenueDoorWho) alone.
 */
enum VenueDoorSignedIn: string
{
    // A free name of the list that matches their profile name: "Is this you?" - yes links the account and they are in;
    // none, or "I'm new": a new participant at once by the join link's rules (CheckInToVenueHandler). A name linked to
    // somebody else's account, a managed (paid) registration or a join link that takes nobody: a host decides
    case PickOrJoin = 'pick';
    // A host decides, whatever their name (the behaviour before the switch)
    case Wait = 'wait';
}
