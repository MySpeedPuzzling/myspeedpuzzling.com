<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\EventSubscriber\ReferralCookieSubscriber;
use SpeedPuzzling\Web\Exceptions\MembershipPaymentPending;
use SpeedPuzzling\Web\Exceptions\PlayerAlreadyHaveMembership;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\MembershipManagement;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\BillingPeriod;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
#[NotInNativeApp]
final class BuyMembershipController extends AbstractController
{
    public function __construct(
        readonly private MembershipManagement $membershipManagement,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PlayerRepository $playerRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/koupit-clenstvi/{period}',
            'en' => '/en/buy-membership/{period}',
            'es' => '/es/comprar-membresia/{period}',
            'ja' => '/ja/メンバーシップ購入/{period}',
            'fr' => '/fr/acheter-adhesion/{period}',
            'de' => '/de/mitgliedschaft-kaufen/{period}',
        ],
        name: 'buy_membership',
        defaults: ['period' => null],
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, null|string $period, Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('homepage');
        }

        $billingPeriod = BillingPeriod::tryFrom($period ?? BillingPeriod::Monthly->value) ?? BillingPeriod::Monthly;

        /** @var null|string $priceLookupKey */
        $priceLookupKey = $request->query->get('priceLookupKey');

        $referralPlayerId = $this->resolveReferralPlayerId($request);

        try {
            $paymentUrl = $this->membershipManagement->getMembershipPaymentUrl($player->locale, $billingPeriod, $priceLookupKey, $referralPlayerId);
        } catch (MembershipPaymentPending $pending) {
            // Paying the open invoice keeps the subscription and its price - no second subscription
            return $this->redirect($pending->hostedInvoiceUrl, 303);
        } catch (PlayerAlreadyHaveMembership) {
            // billing_portal sends players without a Stripe customer back here - e.g. a lifetime voucher member
            if ($player->stripeCustomerId === null) {
                return $this->redirectToRoute('membership');
            }

            return $this->redirectToRoute('billing_portal');
        }

        return $this->redirect($paymentUrl, 303);
    }

    private function resolveReferralPlayerId(Request $request): null|string
    {
        $code = $request->getSession()->get('referral_code')
            ?? $request->cookies->get(ReferralCookieSubscriber::COOKIE_NAME);

        if (!is_string($code) || $code === '') {
            return null;
        }

        try {
            $player = $this->playerRepository->getByCode($code);
        } catch (PlayerNotFound) {
            return null;
        }

        if (!$player->isInReferralProgram()) {
            return null;
        }

        return $player->id->toString();
    }
}
