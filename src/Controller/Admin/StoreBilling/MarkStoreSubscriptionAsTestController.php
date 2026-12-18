<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\StoreBilling;

use SpeedPuzzling\Web\Message\MarkStoreSubscriptionAsTest;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Mark as test purchase" / "Not a test" on a store subscription's admin page: a purchase made with a real card for a
 * test (the store calls it production) joins the test purchases on the admin page. Display only.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class MarkStoreSubscriptionAsTestController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'admin-store-subscription-test';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/admin/store-subscriptions/{storeSubscriptionId}/test', name: 'admin_store_subscription_mark_test', methods: ['POST'])]
    public function __invoke(Request $request, string $storeSubscriptionId): Response
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $isTest = $request->request->getBoolean('test');
        $this->messageBus->dispatch(new MarkStoreSubscriptionAsTest($storeSubscriptionId, $isTest));
        $this->addFlash('success', $isTest ? 'Marked as a test purchase.' : 'No longer marked as a test purchase.');

        return $this->redirectToRoute('admin_store_subscription_detail', ['storeSubscriptionId' => $storeSubscriptionId]);
    }
}
