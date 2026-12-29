<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A blank name, also one of characters nobody sees: there is nothing to know the puzzle by (ImportPuzzleKey).
 */
final class UnlistedPuzzleNameMissing extends \DomainException
{
}
