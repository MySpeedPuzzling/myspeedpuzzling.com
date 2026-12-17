<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Brings the RealtimeKit app's presets to LiveVideoRoles (`myspeedpuzzling:live-video:roles`): creates the missing
 * ones, updates the others. Outside any transaction - RealtimeKit calls only, nothing written here.
 */
readonly final class SyncLiveVideoRoles implements HandledOutsideTransaction
{
    public function __construct(
        public bool $dryRun = false,
    ) {
    }
}
