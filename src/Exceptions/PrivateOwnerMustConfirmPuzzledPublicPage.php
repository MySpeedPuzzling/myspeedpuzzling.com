<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A private player opens their Puzzled public page only after confirming the warning that anyone with the link then
 * watches their year (docs/features/puzzled-2026.md "The public page", Jan 2026-12-09).
 */
final class PrivateOwnerMustConfirmPuzzledPublicPage extends \Exception
{
}
