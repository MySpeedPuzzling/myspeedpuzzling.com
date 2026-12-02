<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What became of one store notification (H §10.3). Null on the row = being processed right now (or crashed mid-way).
 */
enum StoreNotificationOutcome: string
{
    case Synced = 'synced';
    case IgnoredUnknown = 'ignored_unknown';
    case IgnoredDeletedPlayer = 'ignored_deleted_player';
    case IgnoredWrongApp = 'ignored_wrong_app';
    case Test = 'test';
    case Failed = 'failed';

    /**
     * A repeated delivery of a notification with this outcome is answered at once, without processing it again.
     */
    public function isFinal(): bool
    {
        return $this !== self::Failed;
    }
}
