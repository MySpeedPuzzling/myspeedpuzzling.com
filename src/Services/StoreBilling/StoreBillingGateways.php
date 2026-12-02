<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Value\StoreKind;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

readonly class StoreBillingGateways
{
    /** @var array<string, StoreBillingGateway> */
    private array $gateways;

    /**
     * @param iterable<StoreBillingGateway> $gateways
     */
    public function __construct(
        #[AutowireIterator(StoreBillingGateway::TAG)]
        iterable $gateways,
    ) {
        $byStore = [];

        foreach ($gateways as $gateway) {
            $byStore[$gateway->store()->value] = $gateway;
        }

        $this->gateways = $byStore;
    }

    /**
     * @throws StoreApiUnavailable no gateway for the store (not built / not configured)
     */
    public function for(StoreKind $store): StoreBillingGateway
    {
        return $this->gateways[$store->value] ?? throw new StoreApiUnavailable('No billing gateway for ' . $store->value);
    }
}
