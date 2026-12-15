<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\StoreBilling;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Attribute\OnlyInNativeApp;
use SpeedPuzzling\Web\Exceptions\StoreBillingRetryLater;
use SpeedPuzzling\Web\Exceptions\StorePurchaseGone;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayProducts;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The Android app's fast path after a purchase or a restore (H §12.1, §15.3): the page posts the purchase token Play
 * Billing returned (`{"purchaseToken": "...", "productId": "membership", "csrfToken": "..."}`, one call per restored
 * item). The token is only a trigger: the purchase is read from `purchases.subscriptionsv2` and mapped by the account
 * token it carries. Never acknowledged by the app - the server does it after the record (H §12.6).
 */
#[OnlyInNativeApp(bridgeComponent: 'store-subscription')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AttachGooglePlayPurchaseController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $storePurchaseLimiter,
    ) {
    }

    #[Route(path: '/native/store/google/purchases', name: 'native_store_google_attach', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $body = json_decode($request->getContent(), true);
        $purchaseToken = is_array($body) ? ($body['purchaseToken'] ?? null) : null;
        $productId = is_array($body) ? ($body['productId'] ?? null) : null;
        $csrfToken = is_array($body) ? ($body['csrfToken'] ?? null) : null;

        if (
            $profile === null
            || !is_string($purchaseToken)
            || $purchaseToken === ''
            || strlen($purchaseToken) > 1024
            || !is_string($productId)
            || GooglePlayProducts::isMembership($productId) === false
            || !$this->isCsrfTokenValid('store_purchase', is_string($csrfToken) ? $csrfToken : null)
        ) {
            return StorePurchaseAnswer::failed(Response::HTTP_BAD_REQUEST);
        }

        if ($this->storePurchaseLimiter->create($profile->playerId)->consume()->isAccepted() === false) {
            $this->logger->info('Too many store purchase requests from one player', ['player_id' => $profile->playerId]);

            return StorePurchaseAnswer::failed(Response::HTTP_TOO_MANY_REQUESTS);
        }

        try {
            $result = $this->messageBus->dispatch(new SyncStoreSubscription(
                store: StoreKind::GooglePlay,
                storeKey: $purchaseToken,
                claimingPlayerId: $profile->playerId,
            ))->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $exception) {
            // The store does not know this purchase for good (a made-up or long-expired token): nothing to attach
            if ($exception->getWrappedExceptions(StorePurchaseGone::class, true) !== []) {
                $this->logger->info('The app posted a Google Play purchase token Google does not know', ['exception' => $exception]);

                return StorePurchaseAnswer::inactive();
            }

            if ($exception->getWrappedExceptions(StoreBillingRetryLater::class, true) === []) {
                throw $exception;
            }

            // A made-up token reads as "not found" too - the app shows "it will show here within minutes"
            $this->logger->info('Attaching a Google Play purchase failed for now', ['exception' => $exception]);

            return StorePurchaseAnswer::failed();
        }

        assert($result instanceof StoreRecordResult);

        return StorePurchaseAnswer::of($result);
    }
}
