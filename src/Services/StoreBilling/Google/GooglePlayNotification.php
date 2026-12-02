<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Google;

use DateTimeImmutable;
use SpeedPuzzling\Web\Exceptions\InvalidGooglePlayPush;
use SpeedPuzzling\Web\Value\StoreNotificationAction;

/**
 * A Real-time developer notification out of a Pub/Sub push body (H §11.4, §12.3): `{"message": {"data": base64
 * DeveloperNotification, "messageId": …}, "subscription": …}`. Every type → what we do; `subscriptionNotification`
 * carries only the type and the purchase token now (no `subscriptionId`, row G8) - the rest comes from the API read.
 */
final readonly class GooglePlayNotification
{
    /**
     * Type numbers of `subscriptionNotification` (RTDN reference, read 2026-12-02). Unknown numbers are synced anyway.
     */
    public const array SUBSCRIPTION_TYPES = [
        1 => 'SUBSCRIPTION_RECOVERED',
        2 => 'SUBSCRIPTION_RENEWED',
        3 => 'SUBSCRIPTION_CANCELED',
        4 => 'SUBSCRIPTION_PURCHASED',
        5 => 'SUBSCRIPTION_ON_HOLD',
        6 => 'SUBSCRIPTION_IN_GRACE_PERIOD',
        7 => 'SUBSCRIPTION_RESTARTED',
        8 => 'SUBSCRIPTION_PRICE_CHANGE_CONFIRMED',
        9 => 'SUBSCRIPTION_DEFERRED',
        10 => 'SUBSCRIPTION_PAUSED',
        11 => 'SUBSCRIPTION_PAUSE_SCHEDULE_CHANGED',
        12 => 'SUBSCRIPTION_REVOKED',
        13 => 'SUBSCRIPTION_EXPIRED',
        17 => 'SUBSCRIPTION_ITEMS_CHANGED',
        18 => 'SUBSCRIPTION_CANCELLATION_SCHEDULED',
        19 => 'SUBSCRIPTION_PRICE_CHANGE_UPDATED',
        20 => 'SUBSCRIPTION_PENDING_PURCHASE_CANCELED',
        21 => 'SUBSCRIPTION_PLAN_TRANSITION_UPDATED',
        22 => 'SUBSCRIPTION_PRICE_STEP_UP_CONSENT_UPDATED',
    ];

    private function __construct(
        public string $messageId,
        public string $type,
        public StoreNotificationAction $action,
        public null|string $purchaseToken,
        public null|DateTimeImmutable $eventAt,
        /** SUBSCRIPTION_REVOKED / voided purchase: the revocation time (subscriptionsv2 then answers EXPIRED) */
        public null|DateTimeImmutable $revokedAt,
    ) {
    }

    /**
     * @throws InvalidGooglePlayPush
     */
    public static function fromPushBody(string $body, string $packageName, string $expectedSubscription): self
    {
        $push = json_decode($body, true);
        $message = is_array($push) ? ($push['message'] ?? null) : null;

        if (!is_array($message) || !is_string($message['data'] ?? null) || !is_string($message['messageId'] ?? null) || $message['messageId'] === '') {
            throw new InvalidGooglePlayPush('Not a Pub/Sub push body.');
        }

        if ($expectedSubscription !== '' && ($push['subscription'] ?? null) !== $expectedSubscription) {
            throw new InvalidGooglePlayPush('Pushed by another subscription.');
        }

        $notification = json_decode((string) base64_decode($message['data'], true), true);

        if (!is_array($notification)) {
            throw new InvalidGooglePlayPush('The message is no developer notification.');
        }

        if ($packageName === '' || ($notification['packageName'] ?? null) !== $packageName) {
            throw new InvalidGooglePlayPush('A notification of another app.');
        }

        $eventAt = self::milliseconds($notification['eventTimeMillis'] ?? null);
        $messageId = mb_substr($message['messageId'], 0, 128);

        if (is_array($notification['subscriptionNotification'] ?? null)) {
            $subscription = $notification['subscriptionNotification'];
            $typeNumber = $subscription['notificationType'] ?? null;
            $type = is_int($typeNumber) ? (self::SUBSCRIPTION_TYPES[$typeNumber] ?? 'SUBSCRIPTION_TYPE_' . $typeNumber) : 'SUBSCRIPTION_UNKNOWN';

            return new self(
                messageId: $messageId,
                type: $type,
                action: StoreNotificationAction::Sync,
                purchaseToken: self::token($subscription['purchaseToken'] ?? null),
                eventAt: $eventAt,
                revokedAt: $type === 'SUBSCRIPTION_REVOKED' ? $eventAt : null,
            );
        }

        if (is_array($notification['voidedPurchaseNotification'] ?? null)) {
            // A refund or chargeback voided the purchase (row G8)
            return new self($messageId, 'voidedPurchaseNotification', StoreNotificationAction::Sync, self::token($notification['voidedPurchaseNotification']['purchaseToken'] ?? null), $eventAt, $eventAt);
        }

        if (array_key_exists('testNotification', $notification)) {
            return new self($messageId, 'testNotification', StoreNotificationAction::Test, null, $eventAt, null);
        }

        if (is_array($notification['pendingRefundReviewNotification'] ?? null)) {
            // A chargeback we may answer in the console - v1 answers nothing automatically (H §11.4)
            return new self($messageId, 'pendingRefundReviewNotification', StoreNotificationAction::Warn, null, $eventAt, null);
        }

        if (array_key_exists('oneTimeProductNotification', $notification)) {
            // Not sold, not enabled - a misconfiguration
            return new self($messageId, 'oneTimeProductNotification', StoreNotificationAction::Warn, null, $eventAt, null);
        }

        return new self($messageId, 'unknown', StoreNotificationAction::Ignore, null, $eventAt, null);
    }

    private static function token(mixed $value): null|string
    {
        return is_string($value) && $value !== '' && strlen($value) <= 1024 ? $value : null;
    }

    private static function milliseconds(mixed $value): null|DateTimeImmutable
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('U', (string) intdiv((int) $value, 1000));

        return $date === false ? null : $date;
    }
}
