<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The lists of a ranking are not the ones the organiser decided by - somebody else brought or removed one meanwhile.
 */
final class RankingListsChanged extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('The lists of the ranking changed meanwhile.');
    }
}
