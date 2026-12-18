<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;

/**
 * What one store subscription means in plain words, for the admin pages only (/admin/store-subscriptions): one status
 * out of the ledger's state + auto-renew + free trial, whether the player has access from it, and the one date that
 * matters for that status ("Renews on", "Access until", "Refunded on" …). The summary tiles, the rows and the detail
 * page all read it, so a tile always counts exactly the rows that show its status.
 */
readonly final class StoreSubscriptionAdminStatus
{
    public const string TRIAL = 'trial';
    public const string TRIAL_CANCELLED = 'trial_cancelled';
    public const string PAYING = 'paying';
    public const string CANCELLED = 'cancelled';
    public const string GRACE = 'grace';
    public const string BILLING_RETRY = 'billing_retry';
    public const string PENDING = 'pending';
    public const string PAUSED = 'paused';
    public const string EXPIRED = 'expired';
    public const string REFUNDED = 'refunded';
    public const string REPLACED = 'replaced';

    /**
     * The summary tiles: which statuses each one counts
     */
    public const array GROUPS = [
        'paying' => [self::PAYING, self::CANCELLED],
        'trial' => [self::TRIAL, self::TRIAL_CANCELLED],
        'trouble' => [self::GRACE, self::BILLING_RETRY, self::PENDING, self::PAUSED],
        'ended' => [self::EXPIRED, self::REFUNDED, self::REPLACED],
    ];

    /**
     * Label, Bootstrap colour, what it means for the player
     */
    private const array STATUSES = [
        self::PAYING => ['Paying', 'success', 'Paid period running and it renews automatically. Has access.'],
        self::CANCELLED => ['Cancelled', 'secondary', 'Paid for this period, auto-renew turned off: access until the period ends, then it expires.'],
        self::TRIAL => ['Free trial', 'info', 'The store\'s free week: has access, not paid yet. The first payment comes when the trial ends.'],
        self::TRIAL_CANCELLED => ['Trial cancelled', 'secondary', 'Free trial with auto-renew turned off: access until the trial ends, it never gets paid.'],
        self::GRACE => ['Payment failed, grace', 'warning', 'The renewal payment failed; the store\'s grace period keeps access while it retries.'],
        self::BILLING_RETRY => ['Payment failed', 'danger', 'The renewal payment failed and the grace period is over: no access while the store keeps retrying (Apple billing retry, Google account hold).'],
        self::PENDING => ['Payment pending', 'warning', 'Bought, but the money has not arrived yet (Ask to Buy, bank confirmation, slow card): no access yet.'],
        self::PAUSED => ['Paused', 'secondary', 'The player paused it in Google Play: no access until it resumes.'],
        self::EXPIRED => ['Ended', 'light', 'Not renewed (cancelled, or payment never recovered): no access.'],
        self::REFUNDED => ['Refunded', 'dark', 'The store refunded it or the payment was charged back: no access.'],
        self::REPLACED => ['Replaced', 'light', 'Google: a newer purchase (plan change, resubscribe) took over - see that row. No access from this one.'],
    ];

    /**
     * Label, what it means and what to do
     */
    private const array CONFLICTS = [
        'stripe_alive' => ['Also pays on the web', 'Bought while the player\'s web (Stripe) subscription was running: the web one keeps driving the membership, this one takes over when it ends. The player may be paying twice - check and refund one.'],
        'other_store_alive' => ['Also pays in the other store', 'Bought while another app subscription of the player was running (App Store and Google Play): the older one drives the membership. The player may be paying twice.'],
        'other_account' => ['Another account tried it', 'A different MySpeedPuzzling account tried to claim this purchase; it stays with its owner. Assign it below if the other account is right.'],
        'unknown_account' => ['No player', 'No player matches the account the store echoed: nobody gets access from it. Assign it to the right player below.'],
        'discount_not_allowed' => ['Discount without voucher', 'A discounted product bought by a player without a voucher of exactly that discount: it never gives membership.'],
    ];

    /**
     * Store notification types in plain words (Apple: notificationType, Google: the RTDN name)
     */
    private const array NOTIFICATIONS = [
        'SUBSCRIBED' => 'Bought',
        'DID_RENEW' => 'Renewed',
        'DID_CHANGE_RENEWAL_STATUS' => 'Auto-renew turned on/off',
        'DID_CHANGE_RENEWAL_PREF' => 'Plan change chosen',
        'DID_FAIL_TO_RENEW' => 'Renewal payment failed',
        'GRACE_PERIOD_EXPIRED' => 'Grace period over',
        'EXPIRED' => 'Expired',
        'REFUND' => 'Refunded',
        'REFUND_REVERSED' => 'Refund reversed',
        'REVOKE' => 'Revoked (Family Sharing)',
        'OFFER_REDEEMED' => 'Offer redeemed',
        'PRICE_INCREASE' => 'Price increase',
        'RENEWAL_EXTENDED' => 'Renewal extended',
        'CONSUMPTION_REQUEST' => 'Refund request (Apple asks for data)',
        'TEST' => 'Test notification',
        'SUBSCRIPTION_PURCHASED' => 'Bought',
        'SUBSCRIPTION_RENEWED' => 'Renewed',
        'SUBSCRIPTION_RECOVERED' => 'Payment recovered',
        'SUBSCRIPTION_CANCELED' => 'Auto-renew turned off',
        'SUBSCRIPTION_RESTARTED' => 'Auto-renew turned back on',
        'SUBSCRIPTION_IN_GRACE_PERIOD' => 'Payment failed, grace',
        'SUBSCRIPTION_ON_HOLD' => 'Payment failed, on hold',
        'SUBSCRIPTION_PAUSED' => 'Paused',
        'SUBSCRIPTION_PAUSE_SCHEDULE_CHANGED' => 'Pause scheduled or changed',
        'SUBSCRIPTION_EXPIRED' => 'Expired',
        'SUBSCRIPTION_REVOKED' => 'Revoked (refunded)',
        'SUBSCRIPTION_PENDING_PURCHASE_CANCELED' => 'Pending purchase cancelled',
        'SUBSCRIPTION_PRICE_CHANGE_CONFIRMED' => 'Price change confirmed',
        'SUBSCRIPTION_DEFERRED' => 'Renewal deferred',
        'voidedPurchaseNotification' => 'Refund (voided purchase)',
        'testNotification' => 'Test notification',
    ];

    private const array OUTCOMES = [
        'synced' => ['Read from the store', 'success'],
        'ignored_unknown' => ['Ignored: unknown purchase', 'secondary'],
        'ignored_deleted_player' => ['Ignored: player deleted', 'secondary'],
        'ignored_wrong_app' => ['Ignored: another app', 'secondary'],
        'test' => ['Test', 'secondary'],
        'failed' => ['Failed - retried by the reconcile', 'danger'],
    ];

    private function __construct(
        public string $key,
        public string $label,
        public string $tone,
        public string $meaning,
        public bool $hasAccess,
        public null|string $noAccessReason,
        public null|string $dateLabel,
        public null|DateTimeImmutable $date,
    ) {
    }

    /**
     * @param array{state: string, auto_renew: bool, offer_phase?: null|string, expires_at?: null|string, grace_expires_at?: null|string, revoked_at?: null|string, conflict: null|string, shared_ownership: bool, environment?: string, player_id?: null|string, ...} $row
     * @param bool $acceptSandbox STORE_BILLING_ACCEPT_SANDBOX - off, a test-app purchase never gives access
     */
    public static function of(array $row, bool $acceptSandbox = true): self
    {
        $state = StoreSubscriptionState::tryFrom($row['state']);
        $trial = ($row['offer_phase'] ?? null) === 'free_trial';
        $expiresAt = self::date($row['expires_at'] ?? null);

        [$key, $dateLabel, $date] = match ($state) {
            StoreSubscriptionState::Active => match (true) {
                $trial && $row['auto_renew'] => [self::TRIAL, 'First payment on', $expiresAt],
                $trial => [self::TRIAL_CANCELLED, 'Access until', $expiresAt],
                $row['auto_renew'] => [self::PAYING, 'Renews on', $expiresAt],
                default => [self::CANCELLED, 'Access until', $expiresAt],
            },
            StoreSubscriptionState::Grace => [self::GRACE, 'Access until', self::date($row['grace_expires_at'] ?? null) ?? $expiresAt],
            StoreSubscriptionState::BillingRetry => [self::BILLING_RETRY, 'No access since', $expiresAt],
            StoreSubscriptionState::Pending => [self::PENDING, null, null],
            StoreSubscriptionState::Paused => [self::PAUSED, null, null],
            StoreSubscriptionState::Expired => [self::EXPIRED, 'Ended on', $expiresAt],
            StoreSubscriptionState::Revoked => [self::REFUNDED, 'Refunded on', self::date($row['revoked_at'] ?? null) ?? $expiresAt],
            StoreSubscriptionState::Replaced => [self::REPLACED, null, null],
            null => [$row['state'], null, null],
        };

        [$label, $tone, $meaning] = self::STATUSES[$key] ?? [$row['state'], 'secondary', 'Unknown state.'];

        $noAccessReason = match (true) {
            $state?->grantsAccess() !== true => null,
            $row['shared_ownership'] => 'Family Sharing: a shared purchase never gives access.',
            $row['conflict'] === StoreSubscriptionConflict::DiscountNotAllowed->value => 'Discounted product without the matching voucher: never gives access.',
            $row['conflict'] === StoreSubscriptionConflict::UnknownAccount->value,
            array_key_exists('player_id', $row) && $row['player_id'] === null => 'No player is attached.',
            ($row['environment'] ?? null) === StoreEnvironment::Sandbox->value && $acceptSandbox === false => 'Test-app purchase, and this server ignores those (STORE_BILLING_ACCEPT_SANDBOX off).',
            default => null,
        };

        return new self(
            key: $key,
            label: $label,
            tone: $tone,
            meaning: $meaning,
            hasAccess: $state?->grantsAccess() === true && $noAccessReason === null,
            noAccessReason: $noAccessReason,
            dateLabel: $date !== null ? $dateLabel : null,
            date: $date,
        );
    }

    /**
     * @return list<array{key: string, label: string, tone: string, meaning: string}>
     */
    public static function legend(): array
    {
        $legend = [];

        foreach (self::STATUSES as $key => [$label, $tone, $meaning]) {
            $legend[] = ['key' => $key, 'label' => $label, 'tone' => $tone, 'meaning' => $meaning];
        }

        return $legend;
    }

    /**
     * @return list<array{label: string, meaning: string}>
     */
    public static function conflictLegend(): array
    {
        return array_values(array_map(
            static fn (array $conflict): array => ['label' => $conflict[0], 'meaning' => $conflict[1]],
            self::CONFLICTS,
        ));
    }

    /**
     * @return array{label: string, meaning: string}
     */
    public static function conflict(string $conflict): array
    {
        [$label, $meaning] = self::CONFLICTS[$conflict] ?? [$conflict, 'Unknown conflict.'];

        return ['label' => $label, 'meaning' => $meaning];
    }

    public static function notification(string $type): string
    {
        return self::NOTIFICATIONS[$type] ?? $type;
    }

    /**
     * @return array{label: string, tone: string}
     */
    public static function outcome(null|string $outcome): array
    {
        if ($outcome === null) {
            return ['label' => 'Being processed', 'tone' => 'warning'];
        }

        [$label, $tone] = self::OUTCOMES[$outcome] ?? [$outcome, 'secondary'];

        return ['label' => $label, 'tone' => $tone];
    }

    public static function storeName(string $store): string
    {
        return match ($store) {
            StoreKind::AppStore->value => 'App Store',
            StoreKind::GooglePlay->value => 'Google Play',
            default => $store,
        };
    }

    public static function planName(null|string $plan, string $productId): string
    {
        return match ($plan) {
            MembershipPlan::Monthly->value => 'Monthly',
            MembershipPlan::Yearly->value => 'Yearly',
            default => $productId,
        };
    }

    private static function date(null|string $value): null|DateTimeImmutable
    {
        return $value !== null ? new DateTimeImmutable($value, new DateTimeZone('UTC')) : null;
    }
}
