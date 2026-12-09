<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A comment on a result the player may not comment on (docs/features/home-feed/phase-4-comments.md "Who may comment"):
 * unknown, not visible to them, one that never gets comments (needs verification, unfinished, relay leg, tracker-less,
 * secret puzzle), an owner opted out of comments, or a reply to a comment that is not a live top-level comment of it -
 * answered like a result one cannot see.
 */
final class ResultNotCommentable extends NotFoundHttpException
{
}
