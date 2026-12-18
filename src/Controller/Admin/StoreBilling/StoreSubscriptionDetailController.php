<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\StoreBilling;

use SpeedPuzzling\Web\Query\GetAdminStoreSubscriptions;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Value\StoreSubscriptionAdminStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * One store subscription (H §14): a plain summary first (who, which store, paying or not, until when, what needs a
 * look), "Re-sync now" / "Assign to player", the store's notifications in plain words, then every stored field and the
 * last raw store snapshot folded away.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class StoreSubscriptionDetailController extends AbstractController
{
    public function __construct(
        private readonly GetAdminStoreSubscriptions $getAdminStoreSubscriptions,
        private readonly StoreBillingSettings $storeBillingSettings,
    ) {
    }

    #[Route(path: '/admin/store-subscriptions/{storeSubscriptionId}', name: 'admin_store_subscription_detail', methods: ['GET'])]
    public function __invoke(string $storeSubscriptionId): Response
    {
        $subscription = $this->getAdminStoreSubscriptions->detail($storeSubscriptionId);
        $snapshot = $subscription['last_snapshot'] !== null ? json_decode($subscription['last_snapshot'], true) : null;
        $history = $subscription['owner_history'] !== null ? json_decode($subscription['owner_history'], true) : null;

        return $this->render('admin/store_subscriptions/detail.html.twig', [
            'subscription' => $subscription,
            'status' => StoreSubscriptionAdminStatus::of($subscription, $this->storeBillingSettings->acceptSandbox),
            'store_name' => StoreSubscriptionAdminStatus::storeName($subscription['store']),
            'plan_name' => StoreSubscriptionAdminStatus::planName($subscription['plan'], $subscription['product_id']),
            'conflict_text' => $subscription['conflict'] !== null ? StoreSubscriptionAdminStatus::conflict($subscription['conflict']) : null,
            'snapshot' => $snapshot !== null ? json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'notifications' => array_map(
                static fn (array $notification): array => [
                    ...$notification,
                    'label' => StoreSubscriptionAdminStatus::notification($notification['type']),
                    'outcome_text' => StoreSubscriptionAdminStatus::outcome($notification['outcome']),
                ],
                $this->getAdminStoreSubscriptions->notifications($subscription['store'], $subscription['store_key']),
            ),
            'owner_history' => is_array($history) ? $history : [],
        ]);
    }
}
