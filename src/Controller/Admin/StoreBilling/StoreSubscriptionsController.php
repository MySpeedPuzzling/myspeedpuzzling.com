<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\StoreBilling;

use SpeedPuzzling\Web\Query\GetAdminStoreSubscriptions;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The store subscription ledger for admins (H §14): counts by store, environment and state, the rows newest first,
 * filters by conflict and environment. Sandbox rows are counted apart from production ones.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class StoreSubscriptionsController extends AbstractController
{
    public function __construct(
        private readonly GetAdminStoreSubscriptions $getAdminStoreSubscriptions,
    ) {
    }

    #[Route(path: '/admin/store-subscriptions', name: 'admin_store_subscriptions', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $onlyConflicts = $request->query->getBoolean('conflicts');
        $environment = StoreEnvironment::tryFrom($request->query->getString('environment'));

        return $this->render('admin/store_subscriptions/list.html.twig', [
            'counts' => $this->getAdminStoreSubscriptions->counts(),
            'rows' => $this->getAdminStoreSubscriptions->rows($onlyConflicts, $environment?->value),
            'only_conflicts' => $onlyConflicts,
            'environment' => $environment?->value,
            'limit' => GetAdminStoreSubscriptions::LIST_LIMIT,
        ]);
    }
}
