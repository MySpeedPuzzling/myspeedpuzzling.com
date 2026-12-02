<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Exceptions\MembershipPaymentPending;
use SpeedPuzzling\Web\Exceptions\PlayerAlreadyHaveMembership;
use SpeedPuzzling\Web\Message\CreatePlayerStripeCustomer;
use SpeedPuzzling\Web\Query\GetPlayerMembership;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetStoreSubscriptionNotices;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Membership\LiveSubscriptionGuard;
use SpeedPuzzling\Web\Value\BillingPeriod;
use Stripe\Price;
use Stripe\StripeClient;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

readonly final class MembershipManagement
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private RouterInterface $router,
        private StripeClient $stripeClient,
        private GetPlayerProfile $getPlayerProfile,
        private MessageBusInterface $messageBus,
        private GetPlayerMembership $getPlayerMembership,
        private ClockInterface $clock,
        private PlayerRepository $playerRepository,
        private StripeCouponManager $stripeCouponManager,
        private LiveSubscriptionGuard $liveSubscriptionGuard,
        private GetStoreSubscriptionNotices $getStoreSubscriptionNotices,
    ) {
    }

    /**
     * @throws PlayerAlreadyHaveMembership
     * @throws MembershipPaymentPending
     */
    public function getMembershipPaymentUrl(null|string $locale, BillingPeriod $period, null|string $priceLookupKey = null, null|string $referralPlayerId = null): string
    {
        if ($priceLookupKey === null) {
            $priceLookupKey = 'puzzlership_monthly';

            if ($period === BillingPeriod::Yearly) {
                $priceLookupKey = 'puzzlership_yearly';
            }
        }

        $prices = $this->stripeClient->prices->all([
            'lookup_keys' => [$priceLookupKey],
            'expand' => ['data.product'],
        ]);

        $price = $prices->data[0] ?? null;
        assert($price instanceof Price);

        $successUrl = $this->router->generate(
            'stripe_checkout_success',
            parameters: [
                'sessionId' => 'CHECKOUT_SESSION_ID',
                '_locale' => $locale,
            ],
            referenceType: UrlGeneratorInterface::ABSOLUTE_URL
        );
        $successUrl = str_replace('CHECKOUT_SESSION_ID', '{CHECKOUT_SESSION_ID}', $successUrl);

        $cancelUrl = $this->router->generate(
            'membership',
            parameters: [
                '_locale' => $locale,
            ],
            referenceType: UrlGeneratorInterface::ABSOLUTE_URL,
        );

        $userProfile = $this->retrieveLoggedUserProfile->getProfile();
        assert($userProfile !== null);
        $stripeCustomerId = $userProfile->stripeCustomerId ?? $this->createCustomerId($userProfile->playerId, $referralPlayerId);

        $checkoutData = [
            'customer' => $stripeCustomerId,
            'mode' => 'subscription',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'line_items' => [[
                'price' => $price->id,
                'quantity' => 1,
            ]],
        ];

        // Apply claimed discount voucher if available and valid
        $player = $this->playerRepository->get($userProfile->playerId);
        $now = $this->clock->now();

        if ($player->claimedDiscountVoucher !== null && !$player->claimedDiscountVoucher->isExpired($now)) {
            $couponId = $this->stripeCouponManager->getOrCreateCoupon($player->claimedDiscountVoucher);
            $checkoutData['discounts'] = [['coupon' => $couponId]];
        }

        // An in-app purchase waiting for approval (Ask to Buy, SCA) has no membership row yet - when it is approved the
        // store charges next to Stripe, and Apple cannot be refunded by us (review N7)
        foreach ($this->getStoreSubscriptionNotices->forPlayer($userProfile->playerId) as $notice) {
            if ($notice->pending) {
                throw new PlayerAlreadyHaveMembership();
            }
        }

        try {
            $membership = $this->getPlayerMembership->byId($userProfile->playerId);

            // Billed by the App Store / Google Play (an old tab, a purchase in the app meanwhile): one living paid
            // subscription per player (H §13.1). A no-op for every player without an in-app subscription.
            if ($membership->hasLivingStoreSubscription()) {
                throw new PlayerAlreadyHaveMembership();
            }

            if (
                $membership->stripeSubscriptionId !== null
                && (
                    $membership->endsAt === null
                    || $now < $membership->endsAt
                )
            ) {
                throw new PlayerAlreadyHaveMembership();
            }

            // Also keeps the trial below sane - Stripe refuses a trial running until the lifetime date
            if ($membership->hasLifetimeGrant()) {
                throw new PlayerAlreadyHaveMembership();
            }

            // Looks ended here, but a failed renewal ends it here while Stripe keeps the subscription alive
            if ($membership->stripeSubscriptionId !== null) {
                $this->liveSubscriptionGuard->assertNoLiveSubscription($membership->stripeSubscriptionId);
            }

            if ($membership->grantedUntil !== null && $now < $membership->grantedUntil) {
                $daysBetweenTrialEnds = $now->diff($membership->grantedUntil)->days;

                if ($daysBetweenTrialEnds > 0) {
                    $checkoutData['subscription_data'] = [
                        'trial_settings' => [
                            'end_behavior' => [
                                'missing_payment_method' => 'pause',
                            ],
                        ],
                        'trial_period_days' => $daysBetweenTrialEnds,
                    ];
                }
            }
        } catch (MembershipNotFound) {
            // Do nothing, the membership does not exist, do not activate trial
        }

        $checkoutSession = $this->stripeClient->checkout->sessions->create($checkoutData);

        $checkoutUrl = $checkoutSession->url;
        assert($checkoutUrl !== null);

        return $checkoutUrl;
    }

    public function getBillingPortalUrl(string $stripeCustomerId, null|string $locale = null): string
    {
        $returnUrl = $this->router->generate(
            'membership',
            parameters: [
                '_locale' => $locale,
            ],
            referenceType: UrlGeneratorInterface::ABSOLUTE_URL
        );

        $session = $this->stripeClient->billingPortal->sessions->create([
            'customer' => $stripeCustomerId,
            'return_url' => $returnUrl,
        ]);

        return $session->url;
    }

    private function createCustomerId(string $playerId, null|string $referralPlayerId = null): string
    {
        $playerProfile = $this->getPlayerProfile->byId($playerId);

        if ($playerProfile->stripeCustomerId === null) {
            $this->messageBus->dispatch(
                new CreatePlayerStripeCustomer($playerId, $referralPlayerId),
            );

            // Refetch after creation
            $playerProfile = $this->getPlayerProfile->byId($playerId);

            assert($playerProfile->stripeCustomerId !== null);
        }

        return $playerProfile->stripeCustomerId;
    }
}
