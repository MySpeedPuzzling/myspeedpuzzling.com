<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Everything the player suggests about the box waits for a moderator already.
 */
final class PuzzleBoxChangeWaitsAlready extends ConflictHttpException
{
    public function __construct(
        readonly public PuzzleBoxProposal $waiting,
    ) {
        parent::__construct('Everything suggested waits for review already');
    }
}
