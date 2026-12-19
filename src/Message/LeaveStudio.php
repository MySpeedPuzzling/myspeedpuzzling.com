<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Leave the studio" from the guest's personal link (docs/features/online-competitions/venue.md §2.6,
 * `compete_api_studio_answer` with `leave`): their invitation on air ends (`ended` + `onAirTo`) - a reload never puts them
 * back, the hosts see that they left and may invite them again. The handler answers EndedStudioGuest (HandledStamp): only
 * when this message ended it the controller takes them out of the studio - a late repeat must not take out a guest who was
 * invited again meanwhile.
 *
 * The invitation's row is locked for the write (StudioInviteRepository::getForUpdate()).
 */
readonly final class LeaveStudio
{
    public function __construct(
        public string $inviteId,
        // The personal link's participant - an invitation of anybody else is not found
        public string $participantId,
    ) {
    }
}
