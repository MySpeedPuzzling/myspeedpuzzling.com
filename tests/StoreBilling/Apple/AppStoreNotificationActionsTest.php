<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling\Apple;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreNotificationActions;
use SpeedPuzzling\Web\Value\StoreNotificationAction;

/**
 * H §11.3: every App Store Server Notification V2 type (24, read 2026-12-02) → what we do. Unknown types never fail.
 */
final class AppStoreNotificationActionsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, StoreNotificationAction}>
     */
    public static function types(): iterable
    {
        foreach (['SUBSCRIBED', 'DID_RENEW', 'DID_CHANGE_RENEWAL_STATUS', 'DID_CHANGE_RENEWAL_PREF', 'OFFER_REDEEMED', 'DID_FAIL_TO_RENEW', 'GRACE_PERIOD_EXPIRED', 'EXPIRED', 'REFUND', 'REFUND_REVERSED', 'REFUND_DECLINED', 'PRICE_INCREASE', 'RENEWAL_EXTENDED'] as $type) {
            yield $type => [$type, true, StoreNotificationAction::Sync];
        }

        yield 'REVOKE' => ['REVOKE', true, StoreNotificationAction::SyncWithWarning];
        yield 'TEST' => ['TEST', false, StoreNotificationAction::Test];
        yield 'ONE_TIME_CHARGE' => ['ONE_TIME_CHARGE', true, StoreNotificationAction::Warn];
        yield 'RESCIND_CONSENT' => ['RESCIND_CONSENT', false, StoreNotificationAction::Warn];

        foreach (['CONSUMPTION_REQUEST', 'RENEWAL_EXTENSION', 'EXTERNAL_PURCHASE_TOKEN', 'METADATA_UPDATE', 'MIGRATION', 'MIGRATE', 'PRICE_CHANGE', 'UNCLAIM_SEATS'] as $type) {
            yield $type => [$type, true, StoreNotificationAction::Ignore];
        }

        yield 'a new type with a transaction' => ['SOMETHING_NEW', true, StoreNotificationAction::Sync];
        yield 'a new type without one' => ['SOMETHING_NEW', false, StoreNotificationAction::Ignore];
    }

    #[DataProvider('types')]
    public function testEveryTypeMaps(string $type, bool $hasTransaction, StoreNotificationAction $expected): void
    {
        self::assertSame($expected, AppStoreNotificationActions::for($type, $hasTransaction));
    }
}
