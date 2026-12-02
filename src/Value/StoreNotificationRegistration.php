<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum StoreNotificationRegistration
{
    /** New, or failed / crashed before - process it */
    case Process;
    /** Processed before - answer at once */
    case AlreadyDone;
    /** Another delivery is being processed right now - ask the store to retry */
    case InFlight;
}
