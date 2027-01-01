<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Cameras of others on pages that do not show them yet (OnlineCallsWhilePuzzling::offered()): the form has no such choice,
 * this is for whoever sends past it. Thrown before anything was written.
 */
final class OnlineCallsWhilePuzzlingNotOffered extends UnprocessableEntityHttpException
{
    public function __construct()
    {
        parent::__construct('The cameras of others while puzzling can be shown to nobody or on a second screen. Nothing was changed.');
    }
}
