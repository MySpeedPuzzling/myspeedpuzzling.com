<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The card or the box got another puzzle while the moderator had it open - they answer only about what they saw.
 */
final class PuzzleBoxChangedMeanwhile extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('Somebody added a puzzle here while you had it open - look again.');
    }
}
