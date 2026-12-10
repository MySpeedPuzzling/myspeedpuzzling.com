<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use SpeedPuzzling\Web\EventSubscriber\ReferralCookieSubscriber;
use SpeedPuzzling\Web\Message\AttributeReferral;
use SpeedPuzzling\Web\Message\BookGiftVoucherReferralPayout;
use SpeedPuzzling\Web\Message\FulfilGiftVoucherPurchase;
use SpeedPuzzling\Web\Query\GetPurchasedGiftVouchers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Stripe\Exception\ApiErrorException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Stripe's success redirect: creates the vouchers right away if the webhook has not yet (idempotent), then shows them.
 * A SEPA payment still processing shows "we'll e-mail them" - the webhook finishes the job.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
#[NotInNativeApp]
final class GiftVoucherPurchasedController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPurchasedGiftVouchers $getPurchasedGiftVouchers,
        readonly private ClockInterface $clock,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/darkovy-poukaz-zakoupen/{sessionId}',
            'en' => '/en/gift-voucher-purchased/{sessionId}',
            'es' => '/es/cupon-regalo-comprado/{sessionId}',
            'ja' => '/ja/ギフト券購入完了/{sessionId}',
            'fr' => '/fr/bon-cadeau-achete/{sessionId}',
            'de' => '/de/geschenkgutschein-gekauft/{sessionId}',
        ],
        name: 'gift_voucher_purchased',
        requirements: ['sessionId' => 'cs_[A-Za-z0-9_]+'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $sessionId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return $this->redirectToRoute('gift_membership');
        }

        $vouchers = $this->getPurchasedGiftVouchers->ofCheckout($profile->playerId, $sessionId);

        if ($vouchers === []) {
            try {
                $this->messageBus->dispatch(new FulfilGiftVoucherPurchase($sessionId));
            } catch (HandlerFailedException | ApiErrorException $e) {
                // The webhook gets there too - the page says the vouchers are on their way
                $this->logger->warning('Gift voucher purchase could not be fulfilled on the success page', [
                    'checkout_session_id' => $sessionId,
                    'exception' => $e,
                ]);
            }

            $vouchers = $this->getPurchasedGiftVouchers->ofCheckout($profile->playerId, $sessionId);
        }

        $clearReferralCookie = $this->attributeReferral($request, $profile->playerId, $sessionId);

        $response = $this->render('gift_voucher_purchased.html.twig', [
            'vouchers' => $vouchers,
            'now' => $this->clock->now(),
        ]);

        if ($clearReferralCookie) {
            $response->headers->clearCookie(ReferralCookieSubscriber::COOKIE_NAME, '/');
        }

        return $response;
    }

    /**
     * As after a subscription checkout (StripeCheckoutSuccessController): a referral link's cookie or a typed code
     * becomes the buyer's referral, then the gift's referral share is booked (the webhook may have recorded the
     * purchase before the referral existed). Only once the vouchers exist - a reload or a later visit tries again.
     *
     * @return bool whether the referral cookie is to be cleared
     */
    private function attributeReferral(Request $request, string $playerId, string $sessionId): bool
    {
        $sessionReferralCode = $request->getSession()->get('referral_code');
        $cookieReferralCode = $request->cookies->get(ReferralCookieSubscriber::COOKIE_NAME);

        if (!is_string($sessionReferralCode) && !is_string($cookieReferralCode)) {
            return false;
        }

        if ($this->getPurchasedGiftVouchers->ofCheckout($playerId, $sessionId) === []) {
            return false;
        }

        $this->messageBus->dispatch(new AttributeReferral(
            subscriberPlayerId: $playerId,
            sessionReferralCode: is_string($sessionReferralCode) ? $sessionReferralCode : null,
            cookieReferralCode: is_string($cookieReferralCode) ? $cookieReferralCode : null,
        ));
        $this->messageBus->dispatch(new BookGiftVoucherReferralPayout($sessionId));
        $request->getSession()->remove('referral_code');

        return is_string($cookieReferralCode);
    }
}
