<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\StoreBilling;

use SpeedPuzzling\Web\Query\GetAdminStoreSubscriptions;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Value\StoreSubscriptionAdminStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The store subscription ledger for admins (H §14): summary tiles (paying, free trial, payment trouble, ended, needs a
 * look - each split by store), the rows newest first with one plain status and its date. Only real purchases - test
 * ones (`sandbox`: App Review, TestFlight, license testers; or a real-card test an admin marked) have a view of their own.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class StoreSubscriptionsController extends AbstractController
{
    public function __construct(
        private readonly GetAdminStoreSubscriptions $getAdminStoreSubscriptions,
        private readonly StoreBillingSettings $storeBillingSettings,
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

        return $this->render('admin/store_subscriptions/list.html.twig', [
            'tiles' => $tiles,
            'rows' => array_map(
                fn (array $row): array => [
                    ...$row,
                    'status' => StoreSubscriptionAdminStatus::of($row, $this->storeBillingSettings->acceptSandbox),
                    'store_name' => StoreSubscriptionAdminStatus::storeName($row['store']),
                    'plan_name' => StoreSubscriptionAdminStatus::planName($row['plan'], $row['product_id']),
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
