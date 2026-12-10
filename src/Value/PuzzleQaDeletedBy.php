<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who deleted a question, answer or tip (docs/features/home-feed/phase-5-puzzle-qa.md "Edits, deletes, retention") - an
 * audit column; the deleted text is kept 30 days for moderation only, then erased by the daily prune. Nobody but its
 * author and admins deletes an entry (D-delete).
 */
enum PuzzleQaDeletedBy: string
{
    case Author = 'author';
    // An admin ("Remove")
    case Moderator = 'moderator';
    // The author deleted their account: a question others answered stays as an empty tombstone
    case Account = 'account';
    // A puzzle merge left the player with two live tips on the survivor: the older one is dropped (one live tip per player
    // and puzzle) and a revert of the merge brings it back
    case Merge = 'merge';
}
