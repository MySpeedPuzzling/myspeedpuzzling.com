<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Log\LoggerInterface;
use RuntimeException;
use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use SpeedPuzzling\Web\Services\GiftVoucher\GiftVoucherCheckout;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\GiftVoucherOffer;
use Stripe\Exception\ApiErrorException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * POST from the gift page → Stripe Checkout (303). The form opts out of Turbo: a fetch can not follow a redirect to
 * another origin.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
#[NotInNativeApp]
final class BuyGiftVoucherController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'gift_voucher_checkout';

    public function __construct(
        readonly private GiftVoucherCheckout $giftVoucherCheckout,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/koupit-darkovy-poukaz',
            'en' => '/en/buy-gift-voucher',
            'es' => '/es/comprar-cupon-regalo',
            'ja' => '/ja/ギフト券購入',
            'fr' => '/fr/acheter-bon-cadeau',
            'de' => '/de/geschenkgutschein-kaufen',
        ],
        name: 'buy_gift_voucher',
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return $this->redirectToRoute('gift_membership');
        }

        $offer = GiftVoucherOffer::fromMonths($request->request->getInt('months'));
        $quantity = $request->request->getInt('quantity', 1);

        if (
            !$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))
            || $offer === null
            || $quantity < 1
            || $quantity > GiftVoucherOffer::MAX_QUANTITY
        ) {
            $this->addFlash('warning', $this->translator->trans('gift_voucher.flash.try_again'));

            return $this->redirectToRoute('gift_membership', status: Response::HTTP_SEE_OTHER);
        }

        try {
            $url = $this->giftVoucherCheckout->checkoutUrl($profile, $offer, $quantity, $request->getLocale());
        } catch (ApiErrorException | RuntimeException $e) {
            // Stripe unreachable, or the prices not set up yet (myspeedpuzzling:stripe:sync-gift-voucher-prices)
            $this->logger->warning('Gift voucher checkout could not be started', ['exception' => $e]);
            $this->addFlash('warning', $this->translator->trans('gift_voucher.flash.try_again'));

            return $this->redirectToRoute('gift_membership', status: Response::HTTP_SEE_OTHER);
        }

        return $this->redirect($url, Response::HTTP_SEE_OTHER);
    }
}
