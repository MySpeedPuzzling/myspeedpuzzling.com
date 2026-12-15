<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Apple;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\AppStoreTransactionNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidAppStoreSignedData;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Exceptions\StorePurchaseGone;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateway;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use SpeedPuzzling\Web\Value\StoreRecordStatus;
use SpeedPuzzling\Web\Value\StoreSnapshot;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * The App Store side of a sync (H §11.3, §12.4): Get All Subscription Statuses for the chain, its signed transaction and
 * renewal info verified like any notification, mapped onto our states. Unknown environment = production first, then
 * sandbox on 4040010 (row A17).
 */
final readonly class AppStoreBillingGateway implements StoreBillingGateway
{
    public function __construct(
        private AppStoreServerApi $api,
        private AppStoreSignedDataVerifier $verifier,
        private LoggerInterface $logger,
    ) {
    }

    public function store(): StoreKind
    {
        return StoreKind::AppStore;
    }

    public function read(string $storeKey, null|StoreEnvironment $environmentHint): StoreSnapshot
    {
        // The hint first, then the other environment: "not found" in both is final (StorePurchaseGone)
        $environments = $environmentHint === StoreEnvironment::Sandbox
            ? [StoreEnvironment::Sandbox, StoreEnvironment::Production]
            : [StoreEnvironment::Production, StoreEnvironment::Sandbox];

        foreach ($environments as $environment) {
            try {
                return $this->snapshot($storeKey, $this->api->subscriptionStatuses($storeKey, $environment));
            } catch (AppStoreTransactionNotFound) {
                continue;
            }
        }

        throw new StorePurchaseGone('The App Store knows no subscription for this transaction in either environment.');
    }

    public function afterRecord(StoreSnapshot $snapshot, StoreRecordResult $result): void
    {
        // A purchase without our token (offer code, bought on the App Store) that the signed-in player restored:
        // write the token onto it so its renewals map by themselves (H §12.5 rule 4, row A18)
        // Also after an admin assigned the chain to another player: their token on it, so later renewals map to them
        if (
            $result->status !== StoreRecordStatus::Active
            || ($result->accountToken !== null && $result->assignedByAdmin === false)
            || $result->playerAccountToken === null
        ) {
            return;
        }

        try {
            $this->api->setAppAccountToken($snapshot->storeKey, $result->playerAccountToken, $snapshot->environment);
        } catch (StoreApiUnavailable | AppStoreTransactionNotFound $exception) {
            // The ledger row already belongs to the player - only automatic mapping of a later purchase depends on it
            $this->logger->warning('Could not set the app account token on an App Store subscription', [
                'store_subscription_id' => $result->storeSubscriptionId,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $statuses
     *
     * @throws StoreApiUnavailable
     */
    private function snapshot(string $storeKey, array $statuses): StoreSnapshot
    {
        $match = null;

        $groups = is_array($statuses['data'] ?? null) ? $statuses['data'] : [];

        foreach ($groups as $group) {
            $items = is_array($group) && is_array($group['lastTransactions'] ?? null) ? $group['lastTransactions'] : [];

            foreach ($items as $item) {
                if (!is_array($item) || !is_string($item['signedTransactionInfo'] ?? null)) {
                    continue;
                }

                try {
                    $transaction = $this->verifier->verifyTransaction($item['signedTransactionInfo']);
                } catch (InvalidAppStoreSignedData $exception) {
                    // Apple's own answer over TLS failing our checks is not routine (H §12.8: error)
                    $this->logger->error('A transaction from the App Store Server API failed verification', ['exception' => $exception]);

                    throw new StoreApiUnavailable('The App Store answer failed verification.', previous: $exception);
                }

                if ($transaction->originalTransactionId === $storeKey || $transaction->transactionId === $storeKey) {
                    $match = [$item, $transaction];

                    break 2;
                }
            }
        }

        if ($match === null) {
            throw new StoreApiUnavailable('The App Store answer holds no subscription of this transaction.');
        }

        [$item, $transaction] = $match;
        $renewal = [];

        if (is_string($item['signedRenewalInfo'] ?? null)) {
            try {
                $renewal = $this->verifier->verifyRenewalInfo($item['signedRenewalInfo']);
            } catch (InvalidAppStoreSignedData $exception) {
                $this->logger->error('A renewal info from the App Store Server API failed verification', ['exception' => $exception]);

                throw new StoreApiUnavailable('The App Store answer failed verification.', previous: $exception);
            }
        }

        $status = $item['status'] ?? null;
        $state = match ($status) {
            1 => StoreSubscriptionState::Active,
            2 => StoreSubscriptionState::Expired,
            3 => StoreSubscriptionState::BillingRetry,
            4 => StoreSubscriptionState::Grace,
            5 => StoreSubscriptionState::Revoked,
            default => throw new StoreApiUnavailable('Unknown App Store subscription status.'),
        };

        $renewalToken = $renewal['appAccountToken'] ?? null;

        return new StoreSnapshot(
            store: StoreKind::AppStore,
            environment: $transaction->environment,
            storeKey: $transaction->originalTransactionId,
            productId: $transaction->productId,
            plan: AppStoreProducts::plan($transaction->productId),
            state: $state,
            autoRenew: ($renewal['autoRenewStatus'] ?? 0) === 1,
            expiresAt: $transaction->expiresAt,
            startedAt: $transaction->originalPurchaseDate,
            accountToken: $transaction->appAccountToken ?? (is_string($renewalToken) && $renewalToken !== '' ? strtolower($renewalToken) : null),
            graceExpiresAt: AppStoreSignedDataVerifier::milliseconds($renewal['gracePeriodExpiresDate'] ?? null),
            revokedAt: $transaction->revokedAt,
            revocationReason: $transaction->revocationReason,
            offerPhase: $transaction->isFreeTrialOffer ? 'free_trial' : null,
            offerEndsAt: $transaction->isFreeTrialOffer ? $transaction->expiresAt : null,
            latestTransactionId: $transaction->transactionId,
            acknowledged: true,
            ownedByAnotherAccount: $transaction->ownershipType !== 'PURCHASED',
            raw: [
                'status' => $status,
                'transaction' => $transaction->payload,
                'renewalInfo' => $renewal,
            ],
            discountPercent: AppStoreProducts::discountPercent($transaction->productId),
        );
    }
}
