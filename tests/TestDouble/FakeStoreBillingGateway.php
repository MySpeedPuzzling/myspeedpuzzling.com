<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Exceptions\StorePurchaseGone;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateway;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use SpeedPuzzling\Web\Value\StoreSnapshot;

/**
 * A store whose API answers what the test says (or fails), recording what happened after each record.
 */
final class FakeStoreBillingGateway implements StoreBillingGateway
{
    /** @var array<string, StoreSnapshot> */
    public array $answers = [];

    public bool $failing = false;

    /** The store answers that it does not know the purchase, for good (StorePurchaseGone) */
    public bool $gone = false;

    public int $reads = 0;

    /** @var list<StoreRecordResult> */
    public array $afterRecord = [];

    public function __construct(
        private readonly StoreKind $store,
    ) {
    }

    public function answer(StoreSnapshot $snapshot): void
    {
        $this->answers[$snapshot->storeKey] = $snapshot;
    }

    public function store(): StoreKind
    {
        return $this->store;
    }

    public function read(string $storeKey, null|StoreEnvironment $environmentHint): StoreSnapshot
    {
        $this->reads++;

        if ($this->failing) {
            throw new StoreApiUnavailable('The fake store is down');
        }

        if ($this->gone) {
            throw new StorePurchaseGone('The fake store does not know ' . $storeKey);
        }

        return $this->answers[$storeKey] ?? throw new StoreApiUnavailable('The fake store knows no ' . $storeKey);
    }

    public function afterRecord(StoreSnapshot $snapshot, StoreRecordResult $result): void
    {
        $this->afterRecord[] = $result;
    }
}
