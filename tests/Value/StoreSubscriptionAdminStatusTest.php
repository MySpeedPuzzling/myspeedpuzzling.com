<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\StoreSubscriptionAdminStatus;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * The admin page's plain status: state + auto-renew + free trial → one status, its date and whether it gives access.
 */
final class StoreSubscriptionAdminStatusTest extends TestCase
{
    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: null|string, 3: null|string, 4: bool, 5?: bool}>
     */
    public static function rows(): iterable
    {
        $row = ['state' => 'active', 'auto_renew' => true, 'offer_phase' => null, 'expires_at' => '2026-12-21 23:46:15', 'grace_expires_at' => null, 'revoked_at' => null, 'conflict' => null, 'shared_ownership' => false];

        yield 'paying' => [$row, StoreSubscriptionAdminStatus::PAYING, 'Renews on', '2026-12-21', true];
        yield 'cancelled' => [[...$row, 'auto_renew' => false], StoreSubscriptionAdminStatus::CANCELLED, 'Access until', '2026-12-21', true];
        yield 'free trial' => [[...$row, 'offer_phase' => 'free_trial'], StoreSubscriptionAdminStatus::TRIAL, 'First payment on', '2026-12-21', true];
        yield 'cancelled trial' => [[...$row, 'offer_phase' => 'free_trial', 'auto_renew' => false], StoreSubscriptionAdminStatus::TRIAL_CANCELLED, 'Access until', '2026-12-21', true];
        yield 'grace' => [[...$row, 'state' => 'grace', 'grace_expires_at' => '2026-12-28 10:00:00'], StoreSubscriptionAdminStatus::GRACE, 'Access until', '2026-12-28', true];
        yield 'billing retry' => [[...$row, 'state' => 'billing_retry'], StoreSubscriptionAdminStatus::BILLING_RETRY, 'No access since', '2026-12-21', false];
        yield 'pending' => [[...$row, 'state' => 'pending'], StoreSubscriptionAdminStatus::PENDING, null, null, false];
        yield 'paused' => [[...$row, 'state' => 'paused'], StoreSubscriptionAdminStatus::PAUSED, null, null, false];
        yield 'expired' => [[...$row, 'state' => 'expired', 'auto_renew' => false], StoreSubscriptionAdminStatus::EXPIRED, 'Ended on', '2026-12-21', false];
        yield 'refunded' => [[...$row, 'state' => 'revoked', 'revoked_at' => '2026-12-03 18:13:46'], StoreSubscriptionAdminStatus::REFUNDED, 'Refunded on', '2026-12-03', false];
        yield 'replaced' => [[...$row, 'state' => 'replaced'], StoreSubscriptionAdminStatus::REPLACED, null, null, false];
        yield 'active, family sharing' => [[...$row, 'shared_ownership' => true], StoreSubscriptionAdminStatus::PAYING, 'Renews on', '2026-12-21', false];
        yield 'active, discount without voucher' => [[...$row, 'conflict' => 'discount_not_allowed'], StoreSubscriptionAdminStatus::PAYING, 'Renews on', '2026-12-21', false];
        yield 'active, no player' => [[...$row, 'conflict' => 'unknown_account'], StoreSubscriptionAdminStatus::PAYING, 'Renews on', '2026-12-21', false];
        yield 'active, deleted account' => [[...$row, 'player_id' => null], StoreSubscriptionAdminStatus::PAYING, 'Renews on', '2026-12-21', false];
        yield 'active test purchase, sandbox refused' => [[...$row, 'environment' => 'sandbox', 'player_id' => 'x'], StoreSubscriptionAdminStatus::PAYING, 'Renews on', '2026-12-21', false, false];
        yield 'active test purchase, sandbox accepted' => [[...$row, 'environment' => 'sandbox', 'player_id' => 'x'], StoreSubscriptionAdminStatus::PAYING, 'Renews on', '2026-12-21', true, true];
        yield 'active, also Stripe' => [[...$row, 'conflict' => 'stripe_alive'], StoreSubscriptionAdminStatus::PAYING, 'Renews on', '2026-12-21', true];
    }

    /**
     * @param array{state: string, auto_renew: bool, offer_phase?: null|string, expires_at?: null|string, grace_expires_at?: null|string, revoked_at?: null|string, conflict: null|string, shared_ownership: bool, environment?: string, player_id?: null|string} $row
     */
    #[DataProvider('rows')]
    public function testOneStatusOneDate(array $row, string $key, null|string $dateLabel, null|string $date, bool $hasAccess, bool $acceptSandbox = true): void
    {
        $status = StoreSubscriptionAdminStatus::of($row, $acceptSandbox);

        self::assertSame($key, $status->key);
        self::assertSame($dateLabel, $status->dateLabel);
        self::assertSame($date, $status->date?->format('Y-m-d'));
        self::assertSame($hasAccess, $status->hasAccess);
    }

    public function testEveryStateHasAStatusInExactlyOneTileAndInTheLegend(): void
    {
        $legend = array_column(StoreSubscriptionAdminStatus::legend(), 'key');

        foreach (StoreSubscriptionState::cases() as $state) {
            $status = StoreSubscriptionAdminStatus::of(['state' => $state->value, 'auto_renew' => true, 'conflict' => null, 'shared_ownership' => false]);
            $tiles = array_filter(StoreSubscriptionAdminStatus::GROUPS, static fn (array $statuses): bool => in_array($status->key, $statuses, true));

            self::assertCount(1, $tiles, $state->value);
            self::assertContains($status->key, $legend, $state->value);
        }

        self::assertCount(count($legend), array_merge(...array_values(StoreSubscriptionAdminStatus::GROUPS)), 'every legend status sits in a tile');
    }
}
