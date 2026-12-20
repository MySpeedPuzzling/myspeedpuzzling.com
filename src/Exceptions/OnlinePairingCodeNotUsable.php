<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A pairing code that opens nothing - unknown, expired, used or of a link made anew: one answer for all of them
 * (docs/features/online-competitions/venue.md §4), so a guess learns nothing.
 */
final class OnlinePairingCodeNotUsable extends \DomainException
{
}
