<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * An official time ticked on "Your official times" cannot be saved without a question any more: its result was corrected or
 * is gone, or the player has a result on the puzzle meanwhile. Nothing was saved.
 */
final class OfficialTimeNotAdded extends \Exception
{
}
