<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SyncGiftVoucherPrices;
use SpeedPuzzling\Web\Value\GiftVoucherCurrency;
use SpeedPuzzling\Web\Value\GiftVoucherOffer;
use SpeedPuzzling\Web\Value\MembershipPlan;
use Stripe\Price;
use Stripe\Product;
use Stripe\StripeClient;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One product "MySpeedPuzzling membership - gift voucher" (found again by metadata `msp_purpose=gift_voucher`) with a
 * one-time price per GiftVoucherOffer under its lookup key: EUR by default, CZK and USD as currency options, tax
 * inclusive like the subscription prices, the membership product's tax code. Prices can not be changed in Stripe - a
 * different amount creates a new price that takes over the lookup key, the old one is archived.
 */
#[AsMessageHandler]
readonly final class SyncGiftVoucherPricesHandler
{
    public const string PRODUCT_NAME = 'MySpeedPuzzling membership - gift voucher';

    public function __construct(
        private StripeClient $stripeClient,
    ) {
    }

    /**
     * @return list<string> what was (or, in a dry run, would be) done
     */
    public function __invoke(SyncGiftVoucherPrices $message): array
    {
        $report = [];
        $product = $this->findProduct();

        if ($product === null) {
            $report[] = 'Create product "' . self::PRODUCT_NAME . '"';

            if ($message->dryRun) {
                foreach (GiftVoucherOffer::cases() as $offer) {
                    $report[] = sprintf('Create price %s: %s', $offer->lookupKey(), $this->describe($offer));
                }

                return $report;
            }

            $payload = [
                'name' => self::PRODUCT_NAME,
                'metadata' => [GiftVoucherOffer::STRIPE_METADATA_KEY => GiftVoucherOffer::STRIPE_METADATA_VALUE],
            ];

            $taxCode = $this->membershipTaxCode();

            if ($taxCode !== null) {
                $payload['tax_code'] = $taxCode;
            }

            $product = $this->stripeClient->products->create($payload);
        }

        foreach (GiftVoucherOffer::cases() as $offer) {
            $existing = $this->stripeClient->prices->all([
                'lookup_keys' => [$offer->lookupKey()],
                'expand' => ['data.currency_options'],
            ])->data[0] ?? null;

            if ($existing instanceof Price && $existing->active && $this->matches($existing, $offer, $product->id)) {
                $report[] = sprintf('Price %s is up to date (%s)', $offer->lookupKey(), $existing->id);

                continue;
            }

            $report[] = sprintf('%s price %s: %s', $existing === null ? 'Create' : 'Replace', $offer->lookupKey(), $this->describe($offer));

            if ($message->dryRun) {
                continue;
            }

            $this->stripeClient->prices->create([
                'product' => $product->id,
                'currency' => GiftVoucherCurrency::Eur->value,
                'unit_amount' => $offer->amount(GiftVoucherCurrency::Eur),
                'currency_options' => [
                    GiftVoucherCurrency::Czk->value => ['unit_amount' => $offer->amount(GiftVoucherCurrency::Czk), 'tax_behavior' => 'inclusive'],
                    GiftVoucherCurrency::Usd->value => ['unit_amount' => $offer->amount(GiftVoucherCurrency::Usd), 'tax_behavior' => 'inclusive'],
                ],
                'tax_behavior' => 'inclusive',
                'lookup_key' => $offer->lookupKey(),
                'transfer_lookup_key' => true,
                'nickname' => sprintf('Gift voucher %d months', $offer->months()),
                'metadata' => [GiftVoucherOffer::STRIPE_METADATA_KEY => GiftVoucherOffer::STRIPE_METADATA_VALUE, 'months' => (string) $offer->months()],
            ]);

            if ($existing instanceof Price && $existing->active) {
                $this->stripeClient->prices->update($existing->id, ['active' => false]);
            }
        }

        return $report;
    }

    private function findProduct(): null|Product
    {
        foreach ($this->stripeClient->products->all(['active' => true, 'limit' => 100])->autoPagingIterator() as $product) {
            if (($product->metadata[GiftVoucherOffer::STRIPE_METADATA_KEY] ?? null) === GiftVoucherOffer::STRIPE_METADATA_VALUE) {
                return $product;
            }
        }

        return null;
    }

    private function membershipTaxCode(): null|string
    {
        $price = $this->stripeClient->prices->all([
            'lookup_keys' => [MembershipPlan::Monthly->value],
            'expand' => ['data.product'],
        ])->data[0] ?? null;

        if (!$price instanceof Price || !$price->product instanceof Product) {
            return null;
        }

        $taxCode = $price->product->tax_code;

        if ($taxCode === null || is_string($taxCode)) {
            return $taxCode;
        }

        return $taxCode->id;
    }

    private function matches(Price $price, GiftVoucherOffer $offer, string $productId): bool
    {
        $priceProduct = is_string($price->product) ? $price->product : $price->product->id;

        if ($priceProduct !== $productId || $price->type !== Price::TYPE_ONE_TIME || $price->tax_behavior !== 'inclusive') {
            return false;
        }

        if ($price->currency !== GiftVoucherCurrency::Eur->value || $price->unit_amount !== $offer->amount(GiftVoucherCurrency::Eur)) {
            return false;
        }

        $options = $price->currency_options;

        foreach ([GiftVoucherCurrency::Czk, GiftVoucherCurrency::Usd] as $currency) {
            $option = $options?->offsetGet($currency->value);

            if (!$option instanceof \Stripe\StripeObject || $option->offsetGet('unit_amount') !== $offer->amount($currency)) {
                return false;
            }
        }

        return true;
    }

    private function describe(GiftVoucherOffer $offer): string
    {
        return implode(' / ', array_map(
            static fn (GiftVoucherCurrency $currency): string => $currency->format($offer->amount($currency)),
            GiftVoucherCurrency::cases(),
        ));
    }
}
