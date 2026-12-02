<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Component\Security\Core\User\UserInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Query\GetPlayerMembership;
use SpeedPuzzling\Web\Query\GetVoucherFreePeriods;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Membership\MembershipPlanSwitching;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class MembershipController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerMembership $getPlayerMembership,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ClockInterface $clock,
        readonly private PlayerRepository $playerRepository,
        readonly private GetVoucherFreePeriods $getVoucherFreePeriods,
        readonly private MembershipPlanSwitching $membershipPlanSwitching,
        readonly private PlatformDetector $platformDetector,
    ) {
    }

     #[Route(
         path: [
            'cs' => '/clenstvi/',
            'en' => '/en/membership',
            'es' => '/es/membresia',
            'ja' => '/ja/メンバーシップ',
            'fr' => '/fr/adhesion',
            'de' => '/de/mitgliedschaft',
         ],
         name: 'membership',
     )]
    public function __invoke(#[CurrentUser] UserInterface $user, Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return $this->redirectToRoute('homepage');
        }

        $player = $this->playerRepository->get($profile->playerId);
        $now = $this->clock->now();

        try {
            $membership = $this->getPlayerMembership->byId($profile->playerId);
        } catch (MembershipNotFound) {
            $membership = null;
        }

        // The apps get the status only - no prices, plans, voucher, trial or referral (docs/features/mobile-apps/README.md D5)
        if ($this->platformDetector->isNativeApp()) {
            return $this->render('membership/native.html.twig', [
                'membership' => $membership,
                'now' => $now,
            ]);
        }

        $isCzk = $request->getLocale() === 'cs';
        $baseMonthly = $isCzk ? 150 : 6;
        $baseYearly = $isCzk ? 1500 : 60;
        $decimals = $isCzk ? 0 : 2;

        $monthlyPrice = number_format($baseMonthly, $decimals, '.', '');
        $yearlyPrice = number_format($baseYearly, $decimals, '.', '');

        $discountedMonthlyPrice = null;
        $discountedYearlyPrice = null;
        $yearlyPaid = $baseYearly;

        if ($player->claimedDiscountVoucher !== null && !$player->claimedDiscountVoucher->isExpired($now)) {
            $discount = $player->claimedDiscountVoucher->percentageDiscount;

            $discountedMonthlyPrice = number_format($baseMonthly * (100 - $discount) / 100, $decimals, '.', '');
            $discountedYearlyPrice = number_format($baseYearly * (100 - $discount) / 100, $decimals, '.', '');
            $yearlyPaid = $baseYearly * (100 - $discount) / 100;
        }

        return $this->render('membership.html.twig', [
            'membership' => $membership,
            'player' => $player,
            'now' => $now,
            'monthlyPrice' => $monthlyPrice,
            'yearlyPrice' => $yearlyPrice,
            'discountedMonthlyPrice' => $discountedMonthlyPrice,
            'discountedYearlyPrice' => $discountedYearlyPrice,
            // "Works out at €5 / month" under the yearly plan
            'yearlyPerMonthPrice' => number_format($yearlyPaid / 12, $decimals, '.', ''),
            'plan_switch_available' => $this->membershipPlanSwitching->isAvailable(),
            'voucher_free_periods' => $membership !== null ? $this->getVoucherFreePeriods->notEndedForPlayer($profile->playerId, $now) : [],
        ]);
    }
}
