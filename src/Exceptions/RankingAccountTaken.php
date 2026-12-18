<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The MySpeedPuzzling account is another person's of the ranking already.
 */
final class RankingAccountTaken extends ConflictHttpException
{
    public function __construct(
        readonly public string $personId,
    ) {
        parent::__construct('The account belongs to another person of the ranking.');
    }
}
