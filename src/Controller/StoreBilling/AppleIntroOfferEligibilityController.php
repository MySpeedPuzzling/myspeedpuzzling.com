<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\StoreBilling;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Attribute\OnlyInNativeApp;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppleIntroOfferEligibilitySigner;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreProducts;
use SpeedPuzzling\Web\Services\StoreBilling\StoreTrialEligibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * `GET /native/store/apple/intro-eligibility?productId=…&appTransactionId=…` (H §15.1): the signed compact JWS the iOS
 * component passes to `introductoryOfferEligibility(compactJWS:)` - `allowIntroductoryOffer` follows our one trial rule
 * for the signed-in player. Reads only; answered `private, no-store`.
 */
#[OnlyInNativeApp(bridgeComponent: 'store-subscription')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AppleIntroOfferEligibilityController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly StoreTrialEligibility $trialEligibility,
        private readonly AppleIntroOfferEligibilitySigner $signer,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $storePurchaseLimiter,
    ) {
    }

    #[Route(path: '/native/store/apple/intro-eligibility', name: 'native_store_apple_intro_eligibility', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $productId = $request->query->getString('productId');
        $appTransactionId = $request->query->getString('appTransactionId');

        if ($profile === null || AppStoreProducts::isMembership($productId) === false || AppStoreProducts::discountPercent($productId) !== null || preg_match('/^\d{1,32}$/', $appTransactionId) !== 1) {
            return new JsonResponse(['error' => 'invalid'], Response::HTTP_BAD_REQUEST);
        }

        if ($this->storePurchaseLimiter->create($profile->playerId)->consume()->isAccepted() === false) {
            return new JsonResponse(['error' => 'unavailable'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $eligible = $this->trialEligibility->isEligible($profile->playerId);

        try {
            $jws = $this->signer->sign($productId, $eligible, $appTransactionId);
        } catch (StoreApiUnavailable $exception) {
            $this->logger->warning('Could not sign the App Store intro offer eligibility', ['exception' => $exception]);

            return new JsonResponse(['error' => 'unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $response = new JsonResponse(['eligible' => $eligible, 'jws' => $jws]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
