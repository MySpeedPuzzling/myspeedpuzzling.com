<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use SpeedPuzzling\Web\Message\FulfilGiftVoucherPurchase;
use SpeedPuzzling\Web\Query\GetPurchasedGiftVouchers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Stripe\Exception\ApiErrorException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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
    public function __invoke(string $sessionId): Response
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

        return $this->render('gift_voucher_purchased.html.twig', [
            'vouchers' => $vouchers,
            'now' => $this->clock->now(),
        ]);
    }
}
