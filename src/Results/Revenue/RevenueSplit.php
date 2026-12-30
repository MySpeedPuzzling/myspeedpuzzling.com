<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Revenue;

use SpeedPuzzling\Web\Value\Revenue\WholeCrowns;

/**
 * What the revenue of a span is made of (docs/features/revenue.md "The parts"). Net, whole crowns; the five parts add up to
 * `$total`, the platforms too.
 */
final readonly class RevenueSplit
{
    /**
     * @param array<string, int> $platforms web, ios, android
     */
    public function __construct(
        public int $total = 0,
        public array $platforms = ['web' => 0, 'ios' => 0, 'android' => 0],
        /** The first payment of a subscription */
        public int $new = 0,
        public int $newCount = 0,
        /** Of the new ones: the player had paid for an earlier subscription */
        public int $cameBack = 0,
        /** Every later payment of a subscription */
        public int $renewals = 0,
        public int $renewalsCount = 0,
        /** Of the renewals: paid because the plan was changed */
        public int $planChanges = 0,
        /** Gift vouchers and anything else that does not repeat */
        public int $once = 0,
        public int $vouchersCount = 0,
        public int $otherCount = 0,
        /** Refunds and disputes, negative */
        public int $moneyBack = 0,
        public int $refundsCount = 0,
        public int $disputesCount = 0,
        /** Stripe's own invoices to us, negative */
        public int $ownFees = 0,
        /** What the payers paid, before tax and fees, money back not taken off */
        public int $playersPaid = 0,
    ) {
    }

    public function paymentsCount(): int
    {
        return $this->newCount + $this->renewalsCount + $this->vouchersCount + $this->otherCount;
    }

    /**
     * @param list<array{span?: string, platform: string, part: string, kind: string, net_czk: int|string, paid_czk: int|string, payments: int|string, came_back: int|string, plan_changes: int|string}> $rows
     */
    public static function fromRows(array $rows): self
    {
        $parts = ['new' => 0, 'renewal' => 0, 'once' => 0, 'back' => 0, 'own' => 0];
        $platforms = ['web' => 0, 'ios' => 0, 'android' => 0];
        $counts = ['new' => 0, 'renewal' => 0, 'voucher' => 0, 'other' => 0, 'refund' => 0, 'dispute' => 0];
        $paid = $cameBack = $planChanges = 0;

        foreach ($rows as $row) {
            if (!isset($parts[$row['part']], $platforms[$row['platform']])) {
                continue;
            }

            $parts[$row['part']] += (int) $row['net_czk'];
            $platforms[$row['platform']] += (int) $row['net_czk'];
            $paid += (int) $row['paid_czk'];
            $cameBack += (int) $row['came_back'];
            $planChanges += (int) $row['plan_changes'];
            $counted = in_array($row['part'], ['new', 'renewal'], true) ? $row['part'] : $row['kind'];

            if (isset($counts[$counted])) {
                $counts[$counted] += (int) $row['payments'];
            }
        }

        $total = WholeCrowns::of(array_sum($parts));
        $parts = WholeCrowns::split($total, $parts);

        return new self(
            total: $total,
            platforms: WholeCrowns::split($total, $platforms),
            new: $parts['new'],
            newCount: $counts['new'],
            cameBack: $cameBack,
            renewals: $parts['renewal'],
            renewalsCount: $counts['renewal'],
            planChanges: $planChanges,
            once: $parts['once'],
            vouchersCount: $counts['voucher'],
            otherCount: $counts['other'],
            moneyBack: $parts['back'],
            refundsCount: $counts['refund'],
            disputesCount: $counts['dispute'],
            ownFees: $parts['own'],
            playersPaid: WholeCrowns::of($paid),
        );
    }
}
