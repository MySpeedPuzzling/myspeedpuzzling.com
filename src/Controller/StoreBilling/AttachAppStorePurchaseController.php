<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\StoreBilling;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Attribute\OnlyInNativeApp;
use SpeedPuzzling\Web\Exceptions\InvalidAppStoreSignedData;
use SpeedPuzzling\Web\Exceptions\StoreBillingRetryLater;
use SpeedPuzzling\Web\Exceptions\StorePurchaseGone;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreProducts;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreSignedDataVerifier;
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
 * The app's fast path after a purchase or a restore (H §12.1, §15.3): the page posts the transaction StoreKit verified
 * (`{"jws": "...", "csrfToken": "..."}`, one call per restored item). The JWS is verified here like any Apple data - it
 * is the proof that this device's Apple Account owns the subscription, so a purchase without our token can go to the
 * signed-in player (V1-PLAN proposal 2) - and then only triggers the same API read a notification does. Nothing the app
 * sends writes membership.
 */
#[OnlyInNativeApp(bridgeComponent: 'store-subscription')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AttachAppStorePurchaseController extends AbstractController
{
    public function __construct(
        private readonly AppStoreSignedDataVerifier $verifier,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $storePurchaseLimiter,
    ) {
    }

    #[Route(path: '/native/store/apple/purchases', name: 'native_store_apple_attach', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $body = json_decode($request->getContent(), true);
        $jws = is_array($body) ? ($body['jws'] ?? null) : null;
        $csrfToken = is_array($body) ? ($body['csrfToken'] ?? null) : null;

        if ($profile === null || !is_string($jws) || !$this->isCsrfTokenValid('store_purchase', is_string($csrfToken) ? $csrfToken : null)) {
            return StorePurchaseAnswer::failed(Response::HTTP_BAD_REQUEST);
        }

        try {
            $transaction = $this->verifier->verifyTransaction($jws);
        } catch (InvalidAppStoreSignedData $exception) {
            $this->logger->info('Rejected an App Store transaction posted by the app', ['exception' => $exception]);

            return StorePurchaseAnswer::failed(Response::HTTP_BAD_REQUEST);
        }

        if (AppStoreProducts::isMembership($transaction->productId) === false) {
            $this->logger->info('The app posted an App Store transaction of another product', ['product_id' => $transaction->productId]);

            return StorePurchaseAnswer::failed(Response::HTTP_BAD_REQUEST);
        }

        if ($this->storePurchaseLimiter->create($profile->playerId)->consume()->isAccepted() === false) {
            $this->logger->info('Too many store purchase requests from one player', ['player_id' => $profile->playerId]);

            return StorePurchaseAnswer::failed(Response::HTTP_TOO_MANY_REQUESTS);
        }

        try {
            $result = $this->messageBus->dispatch(new SyncStoreSubscription(
                store: StoreKind::AppStore,
                storeKey: $transaction->originalTransactionId,
                environmentHint: $transaction->environment,
                claimingPlayerId: $profile->playerId,
            ))->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $exception) {
            // The store does not know this purchase for good (a made-up or long-expired token): nothing to attach
            if ($exception->getWrappedExceptions(StorePurchaseGone::class, true) !== []) {
                $this->logger->info('The app posted an App Store transaction the App Store does not know', ['exception' => $exception]);

                return StorePurchaseAnswer::inactive();
            }

            if ($exception->getWrappedExceptions(StoreBillingRetryLater::class, true) === []) {
                throw $exception;
            }

            // The purchase went through - the notification brings it within minutes (H §15.3 step 5)
            $this->logger->info('Attaching an App Store purchase failed for now', ['exception' => $exception]);

            return StorePurchaseAnswer::failed();
        }

        assert($result instanceof StoreRecordResult);

        return StorePurchaseAnswer::of($result);
    }
}
