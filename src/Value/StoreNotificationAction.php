<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a verified store notification makes us do - decided from its type alone (H §11.3, §11.4); the state itself
 * always comes from the store API read that a sync makes.
 */
enum StoreNotificationAction: string
{
    /** Re-read the subscription from the store API and record it */
    case Sync = 'sync';
    /** Sync, and a person should look (Apple REVOKE with Family Sharing off) */
    case SyncWithWarning = 'sync_with_warning';
    /** A test notification from the console */
    case Test = 'test';
    /** Nothing to do (unknown or unused type) - recorded, logged at info */
    case Ignore = 'ignore';
    /** Nothing to do automatically, but a person should look (a misconfiguration, a chargeback review) */
    case Warn = 'warn';

    public function syncs(): bool
    {
        return $this === self::Sync || $this === self::SyncWithWarning;
    }

    public function warns(): bool
    {
        return $this === self::Warn || $this === self::SyncWithWarning;
    }
}
