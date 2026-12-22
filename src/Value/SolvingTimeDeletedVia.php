<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a solving time was deleted - stored on its grave (docs/features/api/solving-time-sync.md "Graveyard").
 */
enum SolvingTimeDeletedVia: string
{
    case Web = 'web';
    case Api = 'api';
    // The player kept one copy of a result saved several times (review page, e-mail)
    case DuplicateKeptCopy = 'duplicate_kept_copy';
    // A certain duplicate removed automatically (Undo brings it back with the same id)
    case DuplicateAutoRemoval = 'duplicate_auto_removal';
    // A team the organizer took off the results sheet before anybody claimed it (docs/features/event-results-import)
    case EventImport = 'event_import';
    // The player claimed their spot of an imported event result and said their own copy was the same result
    case EventResultClaim = 'event_result_claim';
    // A result a spreadsheet import added, taken back by its Undo - the player's, or an admin's
    // (docs/features/data-import/adding.md "Undo")
    case ImportUndo = 'import_undo';
    // An online round's result that went to the profile by itself, taken off again before the player touched it -
    // "Keep puzzling", the switch turned off, the official result taken back (AddOnlineResultToProfileHandler)
    case OnlineRound = 'online_round';
    // A guest became the player: the solve both had saved stays once - the partner's result names the player now,
    // the player's own copy went (docs/features/pairs-and-teams/guest-claims.md "One solve, one result")
    case GuestLinkKeptPartnersResult = 'guest_link_partners_result';
}
