<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Google;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateway;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use SpeedPuzzling\Web\Value\StoreSnapshot;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * The Google Play side of a sync (H §11.4, §12.4 - §12.6): `purchases.subscriptionsv2.get` is the source of truth
 * ("You must call the Google Play Developer API after receiving Real-time developer notifications", row G6), mapped
 * onto our states; after a committed record the server acknowledges what it delivers and revokes with a full refund
 * what doubles a living Stripe subscription or was bought at a discount the player has no voucher for.
 */
final readonly class GooglePlayBillingGateway implements StoreBillingGateway
{
    public function __construct(
        private GooglePlayDeveloperApi $api,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function store(): StoreKind
    {
        return StoreKind::GooglePlay;
    }

    public function read(string $storeKey, null|StoreEnvironment $environmentHint): StoreSnapshot
    {
        return self::snapshot($storeKey, $this->api->subscription($storeKey), $this->clock->now());
    }

    public function afterRecord(StoreSnapshot $snapshot, StoreRecordResult $result): void
    {
        try {
            if ($result->shouldRevokeAndRefund) {
                $this->api->revokeWithFullRefund($snapshot->storeKey);
                $this->logger->warning('Google Play purchase revoked with a full refund', [
                    'reason' => $result->status->value,
                    'store_subscription_id' => $result->storeSubscriptionId,
                    'player_id' => $result->playerId,
                ]);

                return;
            }

            if ($result->shouldAcknowledge) {
                $this->api->acknowledge($snapshot->productId, $snapshot->storeKey);
            }
        } catch (StoreApiUnavailable $exception) {
            // Retried by the next sync of the row (a notification, the reconcile cron) - but Google refunds an
            // unacknowledged purchase after 3 days and a failed revoke leaves the player paying twice, so a person
            // looks (warning = Sentry; one issue however often it repeats). Rare: a sync acknowledges only a
            // purchase not acknowledged yet
            $this->logger->warning('Google Play acknowledge / revoke failed for now - the next sync of the row retries it', [
                'store_subscription_id' => $result->storeSubscriptionId,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $purchase the subscriptionsv2 resource
     *
     * @throws StoreApiUnavailable
     */
    public static function snapshot(string $purchaseToken, array $purchase, DateTimeImmutable $now): StoreSnapshot
    {
        $lineItem = self::latestLineItem($purchase['lineItems'] ?? null);

        if ($lineItem === null) {
            throw new StoreApiUnavailable('The Google Play purchase has no line item.');
        }

        $expiresAt = self::time($lineItem['expiryTime'] ?? null);
        $autoRenewingPlan = is_array($lineItem['autoRenewingPlan'] ?? null) ? $lineItem['autoRenewingPlan'] : [];
        $autoRenew = ($autoRenewingPlan['autoRenewEnabled'] ?? false) === true;
        $offerDetails = is_array($lineItem['offerDetails'] ?? null) ? $lineItem['offerDetails'] : [];
        $basePlanId = is_string($offerDetails['basePlanId'] ?? null) ? $offerDetails['basePlanId'] : null;
        $offerPhase = is_array($lineItem['offerPhase'] ?? null) ? $lineItem['offerPhase'] : [];
        $isFreeTrial = array_key_exists('freeTrial', $offerPhase);
        $productId = is_string($lineItem['productId'] ?? null) ? $lineItem['productId'] : '';

        $googleState = $purchase['subscriptionState'] ?? null;
        $state = match ($googleState) {
            'SUBSCRIPTION_STATE_PENDING' => StoreSubscriptionState::Pending,
            'SUBSCRIPTION_STATE_ACTIVE' => StoreSubscriptionState::Active,
            'SUBSCRIPTION_STATE_IN_GRACE_PERIOD' => StoreSubscriptionState::Grace,
            'SUBSCRIPTION_STATE_ON_HOLD' => StoreSubscriptionState::BillingRetry,
            'SUBSCRIPTION_STATE_PAUSED' => StoreSubscriptionState::Paused,
            // Cancelled = auto-renew off; access until the paid period ends (H §11.1)
            'SUBSCRIPTION_STATE_CANCELED' => $expiresAt !== null && $expiresAt > $now ? StoreSubscriptionState::Active : StoreSubscriptionState::Expired,
            'SUBSCRIPTION_STATE_EXPIRED', 'SUBSCRIPTION_STATE_PENDING_PURCHASE_CANCELED' => StoreSubscriptionState::Expired,
            default => throw new StoreApiUnavailable('Unknown Google Play subscription state.'),
        };

        if ($googleState === 'SUBSCRIPTION_STATE_CANCELED') {
            $autoRenew = false;
        }

        $external = is_array($purchase['externalAccountIdentifiers'] ?? null) ? $purchase['externalAccountIdentifiers'] : [];
        $accountToken = is_string($external['obfuscatedExternalAccountId'] ?? null) && $external['obfuscatedExternalAccountId'] !== ''
            ? strtolower($external['obfuscatedExternalAccountId'])
            : null;

        $outOfApp = is_array($purchase['outOfAppPurchaseContext'] ?? null) ? $purchase['outOfAppPurchaseContext'] : [];
        $expiredIdentifiers = is_array($outOfApp['expiredExternalAccountIdentifiers'] ?? null) ? $outOfApp['expiredExternalAccountIdentifiers'] : [];
        $expiredToken = $expiredIdentifiers['obfuscatedExternalAccountId'] ?? null;

        $linked = $purchase['linkedPurchaseToken'] ?? null;
        $orderId = $lineItem['latestSuccessfulOrderId'] ?? ($purchase['latestOrderId'] ?? null);

        return new StoreSnapshot(
            store: StoreKind::GooglePlay,
            // testPurchase is present only for license testers (row G14)
            environment: array_key_exists('testPurchase', $purchase) ? StoreEnvironment::Sandbox : StoreEnvironment::Production,
            storeKey: $purchaseToken,
            productId: $productId,
            plan: GooglePlayProducts::plan($productId, $basePlanId),
            state: $state,
            autoRenew: $autoRenew,
            expiresAt: $expiresAt,
            startedAt: self::time($purchase['startTime'] ?? null),
            accountToken: $accountToken,
            expiredAccountTokens: is_string($expiredToken) && $expiredToken !== '' ? [strtolower($expiredToken)] : [],
            linkedStoreKey: is_string($linked) && $linked !== '' ? $linked : null,
            basePlanId: $basePlanId,
            // Google moves expiryTime to the end of grace (row G9) - no separate grace end
            graceExpiresAt: null,
            offerPhase: $isFreeTrial ? 'free_trial' : null,
            offerEndsAt: $isFreeTrial ? $expiresAt : null,
            latestTransactionId: is_string($orderId) ? mb_substr($orderId, 0, 64) : null,
            acknowledged: ($purchase['acknowledgementState'] ?? null) === 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED',
            raw: $purchase,
            discountPercent: GooglePlayProducts::discountPercent($productId),
        );
    }

    /**
     * @return null|array<string, mixed>
     */
    private static function latestLineItem(mixed $lineItems): null|array
    {
        if (!is_array($lineItems)) {
            return null;
        }

        $latest = null;

        foreach ($lineItems as $lineItem) {
            if (!is_array($lineItem)) {
                continue;
            }

            // Parsed, not compared as strings: "…:00Z" sorts after "…:00.123Z" (review N8)
            $expiry = self::time($lineItem['expiryTime'] ?? null);
            $latestExpiry = $latest !== null ? self::time($latest['expiryTime'] ?? null) : null;

            if ($latest === null || ($expiry !== null && ($latestExpiry === null || $expiry > $latestExpiry))) {
                $latest = $lineItem;
            }
        }

        /** @var null|array<string, mixed> $latest */
        return $latest;
    }

    private static function time(mixed $value): null|DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            $parsed = new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }

        // Whole seconds, as the columns store them - a fraction would make every re-sync look like a renewal
        $seconds = DateTimeImmutable::createFromFormat('U', (string) $parsed->getTimestamp());

        return $seconds === false ? null : $seconds;
    }
}
