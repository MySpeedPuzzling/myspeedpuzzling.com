<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Component\Security\Core\User\UserInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Message\EnsureStoreAccountToken;
use SpeedPuzzling\Web\Query\GetPlayerMembership;
use SpeedPuzzling\Web\Query\GetPurchasedGiftVouchers;
use SpeedPuzzling\Web\Query\IsHintDismissed;
use SpeedPuzzling\Web\Services\GiftVoucher\GiftVoucherPromo;
use SpeedPuzzling\Web\Value\GiftVoucherSeason;
use SpeedPuzzling\Web\Value\HintType;
use SpeedPuzzling\Web\Query\GetStoreSubscriptionNotices;
use SpeedPuzzling\Web\Query\GetVoucherFreePeriods;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\PlayerMembership;
use SpeedPuzzling\Web\Results\StoreSubscriptionNotice;
use SpeedPuzzling\Web\Services\Membership\MembershipPlanSwitching;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StoreBilling\InAppPaywall;
use SpeedPuzzling\Web\Services\StoreBilling\StoreMembershipCatalogue;
use SpeedPuzzling\Web\Services\StoreBilling\StoreTrialEligibility;
use SpeedPuzzling\Web\Value\StoreKind;
use DateTimeImmutable;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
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
        readonly private GetStoreSubscriptionNotices $getStoreSubscriptionNotices,
        readonly private InAppPaywall $inAppPaywall,
        readonly private StoreTrialEligibility $storeTrialEligibility,
        readonly private MessageBusInterface $messageBus,
        readonly private GetPurchasedGiftVouchers $getPurchasedGiftVouchers,
        readonly private IsHintDismissed $isHintDismissed,
        readonly private GiftVoucherPromo $giftVoucherPromo,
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

        // The apps never get the web's prices, plans, voucher, trial or referral (docs/features/mobile-apps/README.md D5)
        if ($this->platformDetector->isNativeApp()) {
            return $this->renderInApp($player, $membership, $now, StoreMembershipCatalogue::planOrNull($request->query->get('plan')));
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
            // In-app store subscriptions that bill nothing here but matter: pending, or paid twice (H §13.2)
            'store_notices' => $this->getStoreSubscriptionNotices->forPlayer($profile->playerId),
            // Gift vouchers (docs/features/gift-vouchers.md): the ones this player bought, and the seasonal strip
            'purchased_gift_vouchers' => $this->getPurchasedGiftVouchers->ofBuyer($profile->playerId),
            'gift_strip' => !$this->giftVoucherPromo->isReleasedTo($profile) && GiftVoucherSeason::isOn($now) && !($this->isHintDismissed)($profile->playerId, HintType::GiftVoucherStrip),
        ]);
    }

    /**
     * H §16.1: a binary that carries the `store-subscription` component sells through its store's billing - the paywall
     * when nothing paid is alive (InAppPaywall); every other app request gets the status page (older binaries, members,
     * Stripe subscribers, lifetime), with Manage / Restore only for a binary that has the component.
     *
     * `$plan` (`?plan=`, an App Store purchase intent - NativeMembershipOpenController) only preselects that plan.
     */
    private function renderInApp(Player $player, null|PlayerMembership $membership, DateTimeImmutable $now, null|string $plan): Response
    {
        // The component and the platform's switch (STORE_BILLING_ENABLED_IOS / _ANDROID): off = the status page as before
        $sells = $this->platformDetector->sellsInApp();
        $appStore = $this->platformDetector->isIos() ? StoreKind::AppStore : StoreKind::GooglePlay;
        $playerId = $player->id->toString();
        $notices = $sells ? $this->getStoreSubscriptionNotices->forPlayer($playerId) : [];

        // A purchase waiting for approval (Ask to Buy, SCA) is not bought a second time
        $purchasePending = array_filter($notices, static fn (StoreSubscriptionNotice $notice): bool => $notice->pending) !== [];

        if ($sells === false || $purchasePending || $this->inAppPaywall->offersTo($membership, $now) === false) {
            return $this->render('membership/native.html.twig', [
                'membership' => $membership,
                'now' => $now,
                'store_component' => $sells,
                'app_store' => $appStore,
                'notices' => $notices,
            ]);
        }

        $accountToken = $player->storeAccountToken?->toString()
            ?? $this->messageBus->dispatch(new EnsureStoreAccountToken($playerId))->last(HandledStamp::class)?->getResult();
        assert(is_string($accountToken));

        return $this->render('membership/native_store.html.twig', [
            'membership' => $membership,
            'now' => $now,
            'app_store' => $appStore,
            'notices' => $notices,
            'account_token' => $accountToken,
            'products' => StoreMembershipCatalogue::forBridge(),
            'preselected_plan' => $plan ?? StoreMembershipCatalogue::MONTHLY,
            'trial_eligible' => $this->storeTrialEligibility->isEligible($playerId),
            'free_days_until' => $membership !== null && InAppPaywall::isActiveOnlyThroughGrant($membership, $now) ? $membership->grantedUntil : null,
        ]);
    }
}
