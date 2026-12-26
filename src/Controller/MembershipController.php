<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Component\Security\Core\User\UserInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\EventSubscriber\AppMetricSubscriber;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Message\EnsureStoreAccountToken;
use SpeedPuzzling\Web\Query\GetPlayerMembership;
use SpeedPuzzling\Web\Query\GetPurchasedGiftVouchers;
use SpeedPuzzling\Web\Query\GetStoreSubscriptionNotices;
use SpeedPuzzling\Web\Query\GetVoucherFreePeriods;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\MembershipNotice;
use SpeedPuzzling\Web\Results\PlayerMembership;
use SpeedPuzzling\Web\Results\StoreSubscriptionNotice;
use SpeedPuzzling\Web\Services\Membership\MembershipPlanSwitching;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\Referral\ReferralCookieToAccount;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StoreBilling\InAppDiscounts;
use SpeedPuzzling\Web\Services\StoreBilling\InAppPaywall;
use SpeedPuzzling\Web\Services\StoreBilling\StoreMembershipCatalogue;
use SpeedPuzzling\Web\Services\StoreBilling\StoreTrialEligibility;
use SpeedPuzzling\Web\Value\AppMetric;
use SpeedPuzzling\Web\Value\PriceText;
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
        readonly private InAppDiscounts $inAppDiscounts,
        readonly private ReferralCookieToAccount $referralCookieToAccount,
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

        // How many look at what a membership offers, on the web and in the apps (AppMetric)
        AppMetricSubscriber::note($request, AppMetric::MembershipPage, $profile->activeMembership ? 'member' : 'not_member', $profile->playerId);

        // A link opened before the account remembered links (or before the account had its player)
        $this->referralCookieToAccount->copy($request, $profile->playerId);

        // The apps never get the web's prices, plans, voucher, trial or referral (docs/features/mobile-apps/README.md D5)
        if ($this->platformDetector->isNativeApp()) {
            return $this->renderInApp($player, $membership, $now, StoreMembershipCatalogue::planOrNull($request->query->get('plan')), PlatformDetector::appVersion((string) $request->headers->get('User-Agent', '')));
        }

        $locale = $request->getLocale();
        $isCzk = $locale === 'cs';
        $baseMonthly = $isCzk ? 150 : 6;
        $baseYearly = $isCzk ? 1500 : 60;
        $written = static fn (int|float $price): string => PriceText::of($price, $isCzk ? 'CZK' : 'EUR', $locale, decimals: $isCzk ? 0 : 2);

        $monthlyPrice = $written($baseMonthly);
        $yearlyPrice = $written($baseYearly);

        $discountedMonthlyPrice = null;
        $discountedYearlyPrice = null;
        $yearlyPaid = $baseYearly;

        if ($player->claimedDiscountVoucher !== null && !$player->claimedDiscountVoucher->isExpired($now)) {
            $discount = $player->claimedDiscountVoucher->percentageDiscount;

            $discountedMonthlyPrice = $written($baseMonthly * (100 - $discount) / 100);
            $discountedYearlyPrice = $written($baseYearly * (100 - $discount) / 100);
            $yearlyPaid = $baseYearly * (100 - $discount) / 100;
        }

        $notice = MembershipNotice::choose($this->getStoreSubscriptionNotices->forPlayer($profile->playerId), $membership, null);

        return $this->render('membership.html.twig', [
            'membership' => $membership,
            'player' => $player,
            'now' => $now,
            'monthlyPrice' => $monthlyPrice,
            'yearlyPrice' => $yearlyPrice,
            'discountedMonthlyPrice' => $discountedMonthlyPrice,
            'discountedYearlyPrice' => $discountedYearlyPrice,
            // "Works out at €5 / month" under the yearly plan
            'yearlyPerMonthPrice' => $written($yearlyPaid / 12),
            'plan_switch_available' => $this->membershipPlanSwitching->isAvailable(),
            'voucher_free_periods' => $membership !== null ? $this->getVoucherFreePeriods->notEndedForPlayer($profile->playerId, $now) : [],
            // A payment problem, or an in-app store subscription that bills nothing here but matters (H §13.2)
            'notice' => $notice,
            'page_notice_first' => $notice !== null,
            // Gift vouchers (docs/features/gift-vouchers.md): the ones this player bought
            'purchased_gift_vouchers' => $this->getPurchasedGiftVouchers->ofBuyer($profile->playerId),
        ]);
    }

    /**
     * H §16.1: a binary that carries the `store-subscription` component sells through its store's billing - the paywall
     * when nothing paid is alive (InAppPaywall); every other app request gets the status page (older binaries, members,
     * Stripe subscribers, lifetime), with Manage / Restore only for a binary that has the component.
     *
     * `$plan` (`?plan=`, an App Store purchase intent - NativeMembershipOpenController) only preselects that plan.
     */
    private function renderInApp(Player $player, null|PlayerMembership $membership, DateTimeImmutable $now, null|string $plan, null|string $appVersion): Response
    {
        // The component and the platform's switch (STORE_BILLING_ENABLED_IOS / _ANDROID): off = the status page as before
        $sells = $this->platformDetector->sellsInApp();
        $appStore = $this->platformDetector->isIos() ? StoreKind::AppStore : StoreKind::GooglePlay;
        $playerId = $player->id->toString();
        $notices = $sells ? $this->getStoreSubscriptionNotices->forPlayer($playerId) : [];

        $notice = $sells ? MembershipNotice::choose($notices, $membership, $appStore) : null;

        // A purchase waiting for approval (Ask to Buy, SCA) is not bought a second time
        $purchasePending = array_filter($notices, static fn (StoreSubscriptionNotice $notice): bool => $notice->pending) !== [];

        if ($sells === false || $purchasePending || $this->inAppPaywall->offersTo($membership, $now) === false) {
            return $this->render('membership/native.html.twig', [
                'membership' => $membership,
                'now' => $now,
                'store_component' => $sells,
                'app_store' => $appStore,
                'notice' => $notice,
                'page_notice_first' => $notice !== null,
            ]);
        }

        $accountToken = $player->storeAccountToken?->toString()
            ?? $this->messageBus->dispatch(new EnsureStoreAccountToken($playerId))->last(HandledStamp::class)?->getResult();
        assert(is_string($accountToken));

        $discount = $this->inAppDiscounts->forPlayer($player, $this->platformDetector->detect(), $appVersion, $now);
        $sellsDiscount = $discount !== null && $discount->isOffered();

        return $this->render('membership/native_store.html.twig', [
            'membership' => $membership,
            'now' => $now,
            'app_store' => $appStore,
            'notice' => $notice,
            'page_notice_first' => $notice !== null,
            'account_token' => $accountToken,
            'products' => StoreMembershipCatalogue::forBridge($sellsDiscount ? $discount->percent : null),
            'discount' => $discount,
            'preselected_plan' => $plan ?? StoreMembershipCatalogue::MONTHLY,
            // The discounted products carry no trial
            'trial_eligible' => $sellsDiscount === false && $this->storeTrialEligibility->isEligible($playerId),
            'free_days_until' => $membership !== null && InAppPaywall::isActiveOnlyThroughGrant($membership, $now) ? $membership->grantedUntil : null,
        ]);
    }
}
