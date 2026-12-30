<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\TeammateWishRefusal;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Asking for somebody on a free place of a pair or team is not possible - thrown before anything changed.
 */
final class TeammateWishRefused extends ConflictHttpException
{
    public function __construct(
        public readonly TeammateWishRefusal $refusal,
    ) {
        parent::__construct(sprintf('Teammate wish refused (%s)', $refusal->value));
    }
}
