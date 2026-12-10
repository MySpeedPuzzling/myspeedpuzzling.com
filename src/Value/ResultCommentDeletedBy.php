<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who deleted a result comment (docs/features/home-feed/phase-4-comments.md "Edits and deletes") - an audit column; the
 * deleted text is kept 30 days for moderation only, then erased by the daily prune
 */
enum ResultCommentDeletedBy: string
{
    case Author = 'author';
    // A registered owner of the result (the tracker or a pair/team member)
    case Owner = 'owner';
    // An admin ("Remove")
    case Moderator = 'moderator';
}
