<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Exceptions\StorePurchaseGone;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use SpeedPuzzling\Web\Value\StoreSnapshot;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One store's server API as SyncStoreSubscriptionHandler needs it: the live read that is the only source of truth (H
 * §11), and the store calls that must follow a committed record (Google acknowledge / revoke, Apple Set App Account
 * Token). Both run outside any transaction.
 */
#[AutoconfigureTag(self::TAG)]
interface StoreBillingGateway
{
    public const string TAG = 'store_billing.gateway';

    public function store(): StoreKind;

    /**
     * @throws StoreApiUnavailable the store did not answer usably - the sync fails, the caller retries
     * @throws StorePurchaseGone the store does not know the purchase, for good - nothing to retry
     */
    public function read(string $storeKey, null|StoreEnvironment $environmentHint): StoreSnapshot;

    /**
     * Never throws: a failure here is logged and retried by the next sync (the record is committed already).
     */
    public function afterRecord(StoreSnapshot $snapshot, StoreRecordResult $result): void;
}
