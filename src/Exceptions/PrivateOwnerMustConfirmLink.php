<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A private player shares a gallery or the photo wall by link only after confirming the warning (docs/features/galleries.md §6.6, D5).
 */
final class PrivateOwnerMustConfirmLink extends \Exception
{
}
