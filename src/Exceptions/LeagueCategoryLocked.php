<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A league's category (solo, pairs, teams) is fixed once it has rounds - its rounds are of that category.
 */
final class LeagueCategoryLocked extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('The category cannot change once the league has rounds.');
    }
}
