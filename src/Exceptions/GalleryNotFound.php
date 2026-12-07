<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A gallery this viewer may not see - unknown, not theirs, blocked, stopped, reset, hidden by moderators or a private owner's link not confirmed: one 404 for all of them, so nobody can tell a block from a reset (docs/features/galleries.md §3.2).
 */
final class GalleryNotFound extends NotFoundHttpException
{
}
