<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use SpeedPuzzling\Web\Value\Platform;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Server switches of in-app store billing.
 *
 * Sandbox purchases (V1-PLAN §5.2, D12, H row A17): App Review and TestFlight buy in Apple's sandbox against our
 * production server, so production accepts them, records `environment = sandbox` and gives membership for their
 * compressed sandbox life. STORE_BILLING_ACCEPT_SANDBOX=0 refuses them - refuse-only: a refused sandbox purchase is
 * still recorded in the ledger, never becomes a membership's writer, a sandbox writer loses access at its next sync,
 * and an unacknowledged Google test purchase is left to Google's automatic refund. Jan accepted it 2026-12-02 (V1-PLAN §7 row 5);
 * the default is accept, because App Review must be able to buy.
 *
 * The free trial in the apps (H §8 option (c); Jan 2026-12-02: a 1-week store intro offer, eligibility decided by our
 * server): STORE_BILLING_OFFER_TRIAL=1 lets StoreTrialEligibility
 * say yes - the paywall then shows the store's intro offer and the Apple eligibility JWS allows it. Off (the default),
 * nobody is eligible: no trial line, Apple signs `allowIntroductoryOffer: false`, Google gets the base plan's offer.
 *
 * Selling per platform (STORE_BILLING_ENABLED_IOS / STORE_BILLING_ENABLED_ANDROID, default off): a shell advertising the
 * `store-subscription` component sells only while its platform's switch is on - turned on once that store's console
 * products exist and a sandbox purchase passed (docs/features/feature_flags.md). Off: the app gets the members' status
 * page as before billing (no paywall, no Manage / Restore, members-only locks without a membership link) and the
 * purchase endpoints answer 404. Server to server (store notifications, the reconcile) is not affected.
 *
 * Discounted products per store (STORE_BILLING_DISCOUNTS_IOS / _ANDROID, percentages separated by commas, default none):
 * what the paywall offers a player with a percentage voucher - display only, StoreDiscountAuthorization decides who gets
 * a discounted membership whatever is listed here. STORE_BILLING_DISCOUNTS_PREVIEW_PLAYERS (player ids separated by
 * commas) sees every discount before that: the account App Review signs in with, and our own test purchases.
 *
 * Nothing sells while LEGAL_TEXTS_V2 is off (review S5): the paywall links the Terms, and only the drafts carry the
 * in-app subscription section - the texts in force describe Stripe. The reconcile warns when a selling switch is on
 * without them, so the pair cannot be left half-done quietly.
 */
final readonly class StoreBillingSettings
{
    public function __construct(
        #[Autowire('%env(bool:STORE_BILLING_ACCEPT_SANDBOX)%')]
        public bool $acceptSandbox,
        #[Autowire('%env(bool:STORE_BILLING_OFFER_TRIAL)%')]
        public bool $offerTrial = false,
        #[Autowire('%env(bool:STORE_BILLING_ENABLED_IOS)%')]
        public bool $enabledIos = false,
        #[Autowire('%env(bool:STORE_BILLING_ENABLED_ANDROID)%')]
        public bool $enabledAndroid = false,
        #[Autowire('%legalTextsV2%')]
        public bool $legalTextsV2 = false,
        /** @var array<null|string> */
        #[Autowire('%env(csv:STORE_BILLING_DISCOUNTS_IOS)%')]
        private array $discountsIos = [],
        /** @var array<null|string> */
        #[Autowire('%env(csv:STORE_BILLING_DISCOUNTS_ANDROID)%')]
        private array $discountsAndroid = [],
        /** @var array<null|string> */
        #[Autowire('%env(csv:STORE_BILLING_DISCOUNTS_PREVIEW_PLAYERS)%')]
        private array $discountsPreviewPlayers = [],
    ) {
    }

    /**
     * The percentages this platform's store sells discounted products of
     *
     * @return list<int>
     */
    public function discountsIn(Platform $platform): array
    {
        $configured = match ($platform) {
            Platform::Ios => $this->discountsIos,
            Platform::Android => $this->discountsAndroid,
            Platform::Web => [],
        };

        return array_values(array_filter(
            array_map(static fn (null|string $percent): int => (int) trim((string) $percent), $configured),
            static fn (int $percent): bool => $percent >= 1 && $percent <= 99,
        ));
    }

    /**
     * Whether this player sees discounted products before a store sells them to everybody. Still only with a voucher.
     */
    public function previewsDiscounts(string $playerId): bool
    {
        return in_array(
            strtolower($playerId),
            array_map(static fn (null|string $id): string => strtolower(trim((string) $id)), $this->discountsPreviewPlayers),
            true,
        );
    }

    /**
     * A selling switch is on, but the Terms with the in-app subscription section are not published - nothing sells
     */
    public function sellingBlockedByLegalTexts(): bool
    {
        return ($this->enabledIos || $this->enabledAndroid) && $this->legalTextsV2 === false;
    }

    /**
     * Whether an app of this platform may sell membership through its store now (never the web - Stripe sells there)
     */
    public function sellsIn(Platform $platform): bool
    {
        if ($this->legalTextsV2 === false) {
            return false;
        }

        return match ($platform) {
            Platform::Ios => $this->enabledIos,
            Platform::Android => $this->enabledAndroid,
            Platform::Web => false,
        };
    }
}
