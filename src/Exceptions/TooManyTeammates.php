<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * More names than the round's pairs or teams have places - the form counts them, so the size changed meanwhile
 */
final class TooManyTeammates extends ConflictHttpException
{
    public function __construct(
        public readonly int $places,
    ) {
        parent::__construct(sprintf('More teammates than a team of %d has places', $places));
    }
}
