<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\StoreBilling;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\StorePurchaseGone;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Query\GetAdminStoreSubscriptions;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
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
 * "Assign to player" (H §14, review B1): support moves a store subscription to the MySpeedPuzzling account that pays for
 * it - a purchase that maps to nobody, a chain of a deleted account, a mix-up between two accounts. The store is read
 * through the same SyncStoreSubscription as always; the record moves the row (history kept), ends the previous owner's
 * access from it and projects the new owner. Apple: their token is written onto the purchase, so renewals map to them.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class AssignStoreSubscriptionController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'admin-store-subscription-assign';

    public function __construct(
        private readonly GetAdminStoreSubscriptions $getAdminStoreSubscriptions,
        private readonly PlayerRepository $playerRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/admin/store-subscriptions/{storeSubscriptionId}/assign', name: 'admin_store_subscription_assign', methods: ['POST'])]
    public function __invoke(Request $request, string $storeSubscriptionId): Response
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $subscription = $this->getAdminStoreSubscriptions->detail($storeSubscriptionId);
        $playerReference = trim($request->request->getString('player'));

        try {
            $player = Uuid::isValid($playerReference)
                ? $this->playerRepository->get($playerReference)
                : $this->playerRepository->getByCode(ltrim($playerReference, '#'));
        } catch (PlayerNotFound) {
            $this->addFlash('danger', 'No player with that code or id.');

            return $this->redirectToRoute('admin_store_subscription_detail', ['storeSubscriptionId' => $storeSubscriptionId]);
        }

        try {
            $result = $this->messageBus->dispatch(new SyncStoreSubscription(
                store: StoreKind::from($subscription['store']),
                storeKey: $subscription['store_key'],
                environmentHint: StoreEnvironment::from($subscription['environment']),
                assignToPlayerId: $player->id->toString(),
            ))->last(HandledStamp::class)?->getResult();
            assert($result instanceof StoreRecordResult);

            $this->logger->info('Admin assigned a store subscription to a player', [
                'store_subscription_id' => $storeSubscriptionId,
                'player_id' => $player->id->toString(),
                'status' => $result->status->value,
            ]);
            $this->addFlash('success', sprintf('Assigned to %s - the store says: %s.', PlayerDisplayName::of($player->name, $player->code), $result->status->value));
        } catch (HandlerFailedException $exception) {
            $this->logger->info('Admin assignment of a store subscription failed', [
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
