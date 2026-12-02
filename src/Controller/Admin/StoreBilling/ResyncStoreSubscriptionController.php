<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\StoreBilling;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\StorePurchaseGone;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Query\GetAdminStoreSubscriptions;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Re-sync now" (H §14): reads the subscription from the store's API through the same SyncStoreSubscription a
 * notification triggers - the admin decides nothing, the store's answer does.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class ResyncStoreSubscriptionController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'admin-store-subscription-resync';

    public function __construct(
        private readonly GetAdminStoreSubscriptions $getAdminStoreSubscriptions,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/admin/store-subscriptions/{storeSubscriptionId}/resync', name: 'admin_store_subscription_resync', methods: ['POST'])]
    public function __invoke(Request $request, string $storeSubscriptionId): Response
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $subscription = $this->getAdminStoreSubscriptions->detail($storeSubscriptionId);

        try {
            $result = $this->messageBus->dispatch(new SyncStoreSubscription(
                store: StoreKind::from($subscription['store']),
                storeKey: $subscription['store_key'],
                environmentHint: StoreEnvironment::from($subscription['environment']),
            ))->last(HandledStamp::class)?->getResult();
            assert($result instanceof StoreRecordResult);

            $this->logger->info('Admin re-synced a store subscription', [
                'store_subscription_id' => $storeSubscriptionId,
                'status' => $result->status->value,
            ]);
            $this->addFlash('success', sprintf('Re-synced from the store: %s.', $result->status->value));
        } catch (HandlerFailedException $exception) {
            $this->logger->info('Admin re-sync of a store subscription failed', [
                'store_subscription_id' => $storeSubscriptionId,
                'exception' => $exception,
            ]);
            $this->addFlash('danger', $exception->getWrappedExceptions(StorePurchaseGone::class, true) !== []
                ? 'The store no longer knows this subscription - nothing changed.'
                : 'The store did not answer - nothing changed. Try again later.');
        }

        return $this->redirectToRoute('admin_store_subscription_detail', ['storeSubscriptionId' => $storeSubscriptionId]);
    }
}
