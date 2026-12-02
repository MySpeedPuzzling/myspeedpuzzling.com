<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\StoreBilling;

use SpeedPuzzling\Web\Query\GetAdminStoreSubscriptions;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * One store subscription (H §14): the ledger row, its notification history, the last raw store snapshot (admin only)
 * and "Re-sync now".
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class StoreSubscriptionDetailController extends AbstractController
{
    public function __construct(
        private readonly GetAdminStoreSubscriptions $getAdminStoreSubscriptions,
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
            'snapshot' => $snapshot !== null ? json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'notifications' => $this->getAdminStoreSubscriptions->notifications($subscription['store'], $subscription['store_key']),
            'owner_history' => is_array($history) ? $history : [],
        ]);
    }
}
