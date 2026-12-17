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
 * The store subscription ledger for admins (H §14): counts by store and state, the rows newest first, a filter by
 * conflict. Only real purchases - test ones (`sandbox`: App Review, TestFlight, license testers) have a view of their own.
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
        $environment = StoreEnvironment::tryFrom($request->query->getString('environment')) ?? StoreEnvironment::Production;
        $counts = $this->getAdminStoreSubscriptions->counts();

        return $this->render('admin/store_subscriptions/list.html.twig', [
            'counts' => array_filter($counts, static fn (array $count): bool => $count['environment'] === $environment->value),
            'rows' => $this->getAdminStoreSubscriptions->rows($onlyConflicts, $environment),
            'only_conflicts' => $onlyConflicts,
            'test_purchases' => $environment === StoreEnvironment::Sandbox,
            'test_purchases_count' => array_sum(array_column(
                array_filter($counts, static fn (array $count): bool => $count['environment'] === StoreEnvironment::Sandbox->value),
                'subscriptions',
            )),
            'limit' => GetAdminStoreSubscriptions::LIST_LIMIT,
        ]);
    }
}
