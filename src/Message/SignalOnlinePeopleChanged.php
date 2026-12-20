<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * What others may know of this player, or what the player wants to see, changed: their name, picture, flag or private
 * profile, a block, their allow list. When they are in an online event these days, its open pages read again who is who
 * (OnlinePeople) - so a block and a private profile count at once, without a new video key
 * (docs/features/online-competitions/venue-parts.md §0).
 *
 * Dispatched by the handlers of those changes with DispatchAfterCurrentBusStamp: handled in the same request, after the
 * change committed. Never fails the change.
 */
readonly final class SignalOnlinePeopleChanged
{
    /**
     * @param bool $venueToo a block or an unblock: the lounge's answer changes too (LoungeVenue::forViewer() leaves out
     *                       the cameras of whoever blocked the viewer) - its cache is forgotten and `online.venue` sent
     */
    public function __construct(
        public string $playerId,
        public bool $venueToo = false,
    ) {
    }
}
