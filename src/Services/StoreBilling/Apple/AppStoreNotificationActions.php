<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Apple;

use SpeedPuzzling\Web\Value\StoreNotificationAction;

/**
 * Every App Store Server Notification V2 type → what we do (H §11.3, 24 types read 2026-12-02). Unknown types never
 * fail: Apple adds types (UNCLAIM_SEATS 2026-11-03) and its own libraries lag the docs - one carrying a transaction is
 * synced (a notification is only a trigger), one without is recorded and ignored.
 */
final class AppStoreNotificationActions
{
    private const array SYNC = [
        'SUBSCRIBED',
        'DID_RENEW',
        'DID_CHANGE_RENEWAL_STATUS',
        'DID_CHANGE_RENEWAL_PREF',
        'OFFER_REDEEMED',
        'DID_FAIL_TO_RENEW',
        'GRACE_PERIOD_EXPIRED',
        'EXPIRED',
        'REFUND',
        'REFUND_REVERSED',
        'REFUND_DECLINED',
        'PRICE_INCREASE',
        'RENEWAL_EXTENDED',
    ];

    private const array IGNORE = [
        // v1 does not answer consumption requests - Apple decides without our data
        'CONSUMPTION_REQUEST',
        'RENEWAL_EXTENSION',
        'EXTERNAL_PURCHASE_TOKEN',
        'METADATA_UPDATE',
        'MIGRATION',
        'MIGRATE',
        'PRICE_CHANGE',
        'UNCLAIM_SEATS',
    ];

    public static function for(string $type, bool $hasTransaction): StoreNotificationAction
    {
        return match (true) {
            $type === 'TEST' => StoreNotificationAction::Test,
            // Family Sharing is off - if it happens anyway, a person looks (H §11.3)
            $type === 'REVOKE' => StoreNotificationAction::SyncWithWarning,
            // Not sold (misconfiguration) / a parent withdrew consent: a person decides, nothing automatic in v1
            $type === 'ONE_TIME_CHARGE', $type === 'RESCIND_CONSENT' => StoreNotificationAction::Warn,
            in_array($type, self::SYNC, true) => StoreNotificationAction::Sync,
            in_array($type, self::IGNORE, true) => StoreNotificationAction::Ignore,
            $hasTransaction => StoreNotificationAction::Sync,
            default => StoreNotificationAction::Ignore,
        };
    }
}
