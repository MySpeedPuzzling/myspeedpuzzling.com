<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * Something the lounge does not take (docs/features/online-competitions/venue-parts.md §4) - answered 200 with the
 * reason, like a refused message, so it is no connection trouble on the page:
 * `still_solving` (the person's run is not over), `closed` (the lounge is not open now), `taken_out` (a host took them
 * out for the rest of the event), `not_in_room` (no video key of the day yet - nobody could hear them), `chat_closed`
 * (hosts only), `too_soon` (the chat's pace - 2 s, slow 30 s), `empty`, `too_long`, `taken` (the id is somebody else's
 * message), `not_found`, `own` (one's own message cannot be reported).
 */
final class LoungeRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct('Lounge refused: ' . $reason);
    }
}
