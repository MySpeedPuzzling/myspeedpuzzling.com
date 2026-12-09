<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The daily prune (docs/features/home-feed/phase-4-comments.md D-retention): the text of comments deleted more than 30
 * days ago is erased; those without live replies are removed.
 */
readonly final class PruneDeletedResultComments
{
}
