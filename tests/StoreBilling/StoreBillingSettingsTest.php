<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Message\RecordStoreSubscriptionState;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\StoreKind;

final class StoreBillingSettingsTest extends TestCase
{
    /**
     * Review S5: the paywall links the Terms, and only the LEGAL_TEXTS_V2 drafts carry the in-app subscription section
     */
    public function testNothingSellsWhileTheLegalDraftsAreOff(): void
    {
        $settings = new StoreBillingSettings(acceptSandbox: true, enabledIos: true, enabledAndroid: true, legalTextsV2: false);

        self::assertFalse($settings->sellsIn(Platform::Ios));
        self::assertFalse($settings->sellsIn(Platform::Android));
        self::assertTrue($settings->sellingBlockedByLegalTexts(), 'the reconcile warns about it');
    }

    public function testEachPlatformHasItsSwitchAndTheWebNeverSellsInAStore(): void
    {
        $settings = new StoreBillingSettings(acceptSandbox: true, enabledIos: true, enabledAndroid: false, legalTextsV2: true);

        self::assertTrue($settings->sellsIn(Platform::Ios));
        self::assertFalse($settings->sellsIn(Platform::Android));
        self::assertFalse($settings->sellsIn(Platform::Web));
        self::assertFalse($settings->sellingBlockedByLegalTexts());
    }

    /**
     * Review S8: the store read and the record of one subscription share one lock
     */
    public function testTheSyncAndTheRecordOfOneSubscriptionShareTheLock(): void
    {
        $sync = new SyncStoreSubscription(StoreKind::GooglePlay, 'token-1');

        self::assertSame(RecordStoreSubscriptionState::lockKeyOf(StoreKind::GooglePlay, 'token-1'), $sync->lockKey());
    }
}
