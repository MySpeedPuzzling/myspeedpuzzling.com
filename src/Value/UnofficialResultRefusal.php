<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why an unofficial result was not saved (venue-parts.md §5 "Rules") - the translation key is
 * `unofficial_results.refusal.<value>`
 */
enum UnofficialResultRefusal: string
{
    // The round takes no unofficial results now: not ended yet, its days are over, or 0 days
    case Closed = 'closed';
    // A wrong passcode or a closed venue - one answer for both, as at check-in
    case Door = 'door';
    // Somebody of the names has an official result or a finish in the round
    case HasResult = 'has_result';
    // A host's Accept: somebody of the names got an official result or a finish in the round after the send
    case OfficialResultSince = 'official_result_since';
    // Somebody else sent one with this name already
    case AlreadySent = 'already_sent';
    // Theirs was accepted - it no longer changes
    case AlreadyAccepted = 'already_accepted';
    case NameMissing = 'name_missing';
    // Neither a time nor the pieces, or both
    case ResultMissing = 'result_missing';
    // Pieces not between 1 and the puzzle's pieces less one, a time of 0 or over a day
    case ResultInvalid = 'result_invalid';
    case TooManyNames = 'too_many_names';
    case PhotoUnreadable = 'photo_unreadable';
    // The event's online venue door wants a MySpeedPuzzling account (VenueDoorPolicy::$accountRequired)
    case AccountRequired = 'account_required';

    public function translationKey(): string
    {
        return 'unofficial_results.refusal.' . $this->value;
    }
}
