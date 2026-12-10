<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\GiftVoucher;

use SpeedPuzzling\Web\Message\CreatePlayerStripeCustomer;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\GiftVoucherCurrency;
use SpeedPuzzling\Web\Value\GiftVoucherOffer;
use Stripe\Price;
use Stripe\StripeClient;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A one-time Stripe Checkout for gift vouchers (docs/features/gift-vouchers.md "Flow" 2). The currency is the one the
 * gift page showed, so the buyer pays exactly that amount. A claimed discount voucher is never applied - it is for the
 * player's own subscription. Stripe sends the receipt and the invoice (`invoice_creation`); the vouchers come from
 * FulfilGiftVoucherPurchase.
 */
readonly final class GiftVoucherCheckout
{
    public function __construct(
        private StripeClient $stripeClient,
        private UrlGeneratorInterface $urlGenerator,
        private MessageBusInterface $messageBus,
        private GetPlayerProfile $getPlayerProfile,
    ) {
    }

    public function checkoutUrl(PlayerProfile $buyer, GiftVoucherOffer $offer, int $quantity, string $locale): string
    {
        $quantity = max(1, min(GiftVoucherOffer::MAX_QUANTITY, $quantity));

        $price = $this->stripeClient->prices->all([
            'lookup_keys' => [$offer->lookupKey()],
            'active' => true,
        ])->data[0] ?? null;

        if (!$price instanceof Price) {
            throw new \RuntimeException(sprintf('Stripe has no active price "%s" - run myspeedpuzzling:stripe:sync-gift-voucher-prices.', $offer->lookupKey()));
        }

        $successUrl = str_replace(
            'CHECKOUT_SESSION_ID',
            '{CHECKOUT_SESSION_ID}',
            $this->urlGenerator->generate('gift_voucher_purchased', ['sessionId' => 'CHECKOUT_SESSION_ID', '_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL),
        );

        $metadata = [
            GiftVoucherOffer::STRIPE_METADATA_KEY => GiftVoucherOffer::STRIPE_METADATA_VALUE,
            'player_id' => $buyer->playerId,
            'months' => (string) $offer->months(),
            'quantity' => (string) $quantity,
            'locale' => $locale,
        ];

        $session = $this->stripeClient->checkout->sessions->create([
            'mode' => 'payment',
            'customer' => $this->stripeCustomerId($buyer),
            'currency' => GiftVoucherCurrency::forLocale($locale)->value,
            'line_items' => [[
                'price' => $price->id,
                'quantity' => $quantity,
            ]],
            'invoice_creation' => ['enabled' => true],
            'metadata' => $metadata,
            // Refunds and disputes arrive with the payment, not the session
            'payment_intent_data' => ['metadata' => $metadata],
            'locale' => $locale,
            'success_url' => $successUrl,
            'cancel_url' => $this->urlGenerator->generate('gift_membership', ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);

        $url = $session->url;
        assert(is_string($url));

        return $url;
    }

    private function stripeCustomerId(PlayerProfile $buyer): string
    {
        if ($buyer->stripeCustomerId !== null) {
            return $buyer->stripeCustomerId;
        }

        $this->messageBus->dispatch(new CreatePlayerStripeCustomer($buyer->playerId));
        $customerId = $this->getPlayerProfile->byId($buyer->playerId)->stripeCustomerId;
        assert($customerId !== null);

        return $customerId;
    }
}
