<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\WholeTeamRefusal;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A step in a pair or team that one person registered is not possible - thrown before anything changed.
 */
final class WholeTeamRefused extends ConflictHttpException
{
    public function __construct(
        public readonly WholeTeamRefusal $refusal,
    ) {
        parent::__construct(sprintf('Whole team refused (%s)', $refusal->value));
    }
}
