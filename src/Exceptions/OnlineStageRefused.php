<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\StageRefusal;

/**
 * A host's click on the stage or the slides that changed nothing, and why (StageRefusal)
 */
final class OnlineStageRefused extends \DomainException
{
    public function __construct(
        public readonly StageRefusal $refusal,
    ) {
        parent::__construct('Stage change refused: ' . $refusal->value);
    }
}
