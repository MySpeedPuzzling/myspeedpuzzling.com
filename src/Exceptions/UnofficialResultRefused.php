<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\UnofficialResultRefusal;

/**
 * An unofficial result that was not saved, and why (UnofficialResultRefusal) - nothing changed
 */
final class UnofficialResultRefused extends \DomainException
{
    public function __construct(
        public readonly UnofficialResultRefusal $refusal,
    ) {
        parent::__construct('Unofficial result refused: ' . $refusal->value);
    }
}
