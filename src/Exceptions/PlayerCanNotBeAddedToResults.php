<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * One of the people picked may not be put on many of the player's results at once: a block either way, or they took
 * themselves off that player's imported results. Never says which of them, nor why.
 */
final class PlayerCanNotBeAddedToResults extends \Exception
{
}
