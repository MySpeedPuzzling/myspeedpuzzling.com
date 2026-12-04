<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A league has exactly one home: a series or an organization (docs/features/leagues/README.md "Home") - none, both, or one that does not exist is refused.
 */
final class LeagueHomeInvalid extends UnprocessableEntityHttpException
{
    public function __construct(string $message = 'A league needs exactly one home: a series or an organization.')
    {
        parent::__construct($message);
    }
}
