<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A reaction on a result the player may not react to (docs/features/home-feed/phase-3-reactions-share.md "Who may
 * react"): unknown, not visible to them, their own, or one that never gets reactions (needs verification, unfinished,
 * relay leg, tracker-less, secret puzzle) - answered like a result one cannot see.
 */
final class ResultNotReactable extends NotFoundHttpException
{
}
