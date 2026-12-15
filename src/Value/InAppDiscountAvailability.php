<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum InAppDiscountAvailability: string
{
    /** The paywall sells the store's discounted products */
    case Offered = 'offered';
    /** This app version ignores discounted products - nothing is sold until it is updated */
    case AppUpdateNeeded = 'app_update_needed';
    /** The store has no product of this percentage - the paywall sells the standard ones and says so */
    case NotInThisStore = 'not_in_this_store';
}
