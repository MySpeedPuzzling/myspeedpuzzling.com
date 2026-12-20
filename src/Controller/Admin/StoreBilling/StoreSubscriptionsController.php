<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\StoreBilling;

use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetAdminStoreSubscriptions;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Services\StoreBilling\StoreSubscriptionsChartFactory;
use SpeedPuzzling\Web\Value\MembershipPlan;
use SpeedPuzzling\Web\Value\StoreSubscriptionAdminStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The store subscription ledger for admins (H §14): summary tiles (paying, free trial, payment trouble, ended, needs a
 * look - each split by store), the last 30 days' new purchases per day by plan and the running total as its own chart, the rows newest purchase first (when the purchase reached us, never a later sync) with one plain status and its date. Only real purchases - test
 * ones (`sandbox`: App Review, TestFlight, license testers; or a real-card test an admin marked) have a view of their own.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class StoreSubscriptionsController extends AbstractController
{
    public function __construct(
        private readonly GetAdminStoreSubscriptions $getAdminStoreSubscriptions,
        private readonly StoreBillingSettings $storeBillingSettings,
        private readonly StoreSubscriptionsChartFactory $chartFactory,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(path: '/admin/store-subscriptions', name: 'admin_store_subscriptions', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $needsAttention = $request->query->getBoolean('attention');
        $testPurchases = $request->query->getBoolean('tests');

        $tiles = [];
        foreach ([...array_keys(StoreSubscriptionAdminStatus::GROUPS), 'attention'] as $tile) {
            $tiles[$tile] = ['total' => 0, 'app_store' => 0, 'google_play' => 0, 'cancelled' => 0];
        }

        $testPurchasesCount = 0;

        foreach ($this->getAdminStoreSubscriptions->summary() as $row) {
            $testPurchasesCount += $row['is_test'] ? $row['subscriptions'] : 0;

            if ($row['is_test'] !== $testPurchases) {
                continue;
            }

            $status = StoreSubscriptionAdminStatus::of($row);
            $groups = array_keys(array_filter(
                StoreSubscriptionAdminStatus::GROUPS,
                static fn (array $statuses): bool => in_array($status->key, $statuses, true),
            ));

            if ($row['needs_attention']) {
                $groups[] = 'attention';
            }

            foreach ($groups as $group) {
                $tiles[$group]['total'] += $row['subscriptions'];
                $tiles[$group][$row['store']] = ($tiles[$group][$row['store']] ?? 0) + $row['subscriptions'];

                if ($group !== 'attention' && in_array($status->key, [StoreSubscriptionAdminStatus::CANCELLED, StoreSubscriptionAdminStatus::TRIAL_CANCELLED], true)) {
                    $tiles[$group]['cancelled'] += $row['subscriptions'];
                }
            }
        }

        $to = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
        $from = $to->modify('-29 days');
        $newPerDay = $this->getAdminStoreSubscriptions->newPerDay($from, $to, $testPurchases);
        $newInPeriod = ['monthly' => 0, 'yearly' => 0, 'other' => 0];

        foreach ($newPerDay['days'] as $day) {
            $newInPeriod['monthly'] += $day['monthly'];
            $newInPeriod['yearly'] += $day['yearly'];
            $newInPeriod['other'] += $day['other'];
        }

        return $this->render('admin/store_subscriptions/list.html.twig', [
            'tiles' => $tiles,
            'new_chart' => $this->chartFactory->newPerDay($newPerDay, $from, $to),
            'total_chart' => $this->chartFactory->totalSoFar($newPerDay, $from, $to),
            'new_in_period' => $newInPeriod,
            'plan_colors' => [
                'monthly' => StoreSubscriptionsChartFactory::MONTHLY_COLOR,
                'yearly' => StoreSubscriptionsChartFactory::YEARLY_COLOR,
            ],
            'rows' => array_map(
                fn (array $row): array => [
                    ...$row,
                    'status' => StoreSubscriptionAdminStatus::of($row, $this->storeBillingSettings->acceptSandbox),
                    'store_name' => StoreSubscriptionAdminStatus::storeName($row['store']),
                    'plan_name' => StoreSubscriptionAdminStatus::planName($row['plan'], $row['product_id']),
                    'plan_key' => match ($row['plan']) {
                        MembershipPlan::Monthly->value => 'monthly',
                        MembershipPlan::Yearly->value => 'yearly',
                        default => null,
                    },
                    'conflict_text' => $row['conflict'] !== null ? StoreSubscriptionAdminStatus::conflict($row['conflict']) : null,
                ],
                $this->getAdminStoreSubscriptions->rows($needsAttention, $testPurchases),
            ),
            'needs_attention' => $needsAttention,
            'test_purchases' => $testPurchases,
            'test_purchases_count' => $testPurchasesCount,
            'legend' => StoreSubscriptionAdminStatus::legend(),
            'conflict_legend' => StoreSubscriptionAdminStatus::conflictLegend(),
            'limit' => GetAdminStoreSubscriptions::LIST_LIMIT,
        ]);
    }
}
