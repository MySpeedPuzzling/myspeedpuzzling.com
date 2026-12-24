<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use RuntimeException;

/**
 * The guest stood on the Stage no more once their key of the public stage meeting was made (a Thank you, their round's
 * countdown meanwhile): the participant just made there is deleted again, no key (LiveVideoKeys::stageGuest())
 */
final class NotStandingOnStage extends RuntimeException
{
}
