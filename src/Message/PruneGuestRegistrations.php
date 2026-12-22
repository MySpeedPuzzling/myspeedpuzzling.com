<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Hourly (`myspeedpuzzling:prune-guest-registrations`): registrations without an account whose link nobody confirmed in time
 * are deleted (docs/features/competitions-management/registration.md "Without an account"). The handler returns how many.
 */
readonly final class PruneGuestRegistrations
{
}
