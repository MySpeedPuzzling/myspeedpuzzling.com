<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\StoreBilling\StoreMembershipCatalogue;
use SpeedPuzzling\Web\Value\StoreKind;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Which product the in-app paywall shows and buys (tests/store-paywall-harness.js): the store returns the standard and
 * the discounted product of one plan, and only the ids tell them apart - docs/features/mobile-apps/in-app-discounts.md.
 */
final class StorePaywallScriptTest extends TestCase
{
    /**
     * @return iterable<string, array{StoreKind, bool}>
     */
    public static function answers(): iterable
    {
        foreach (StoreKind::cases() as $store) {
            yield $store->value . ', standard first' => [$store, false];
            yield $store->value . ', discounted first' => [$store, true];
        }
    }

    #[DataProvider('answers')]
    public function testTheDiscountedProductIsShownAndBought(StoreKind $store, bool $discountedFirst): void
    {
        $products = [self::product($store, null), self::product($store, 20)];
        $did = $this->paywall($store, 20, $discountedFirst ? array_reverse($products) : $products);

        self::assertSame(['span:Standard price:', 's:€6.00', 'span:€4.80', 'span:/ month'], $did['plans'][0]);
        self::assertNull($did['plans'][1], 'the store returned no yearly product');
        self::assertIsArray($did['purchase']);

        if ($store === StoreKind::AppStore) {
            self::assertSame('com.myspeedpuzzling.membership.monthly.d20', $did['purchase']['productId']);
        } else {
            self::assertSame('membership.d20', $did['purchase']['productId']);
            self::assertSame('monthly', $did['purchase']['basePlanId']);
            self::assertSame('offer-20', $did['purchase']['offerToken']);
        }
    }

    #[DataProvider('answers')]
    public function testWithoutADiscountTheStandardProductIsSold(StoreKind $store, bool $discountedFirst): void
    {
        $did = $this->paywall($store, null, [self::product($store, null)]);

        self::assertSame(['span:€6.00', 'span:/ month'], $did['plans'][0]);
        self::assertSame(['warning:No connection'], $did['messages'], 'what went wrong, in the notice of its tone');
        self::assertIsArray($did['purchase']);
        self::assertSame($store === StoreKind::AppStore ? 'com.myspeedpuzzling.membership.monthly' : 'membership', $did['purchase']['productId']);
    }

    /**
     * The promise is the discount: the full price never takes its place
     */
    public function testAMissingDiscountedProductSellsNothing(): void
    {
        $did = $this->paywall(StoreKind::AppStore, 20, [self::product(StoreKind::AppStore, null)]);

        self::assertSame([null, null], $did['plans']);
        self::assertNull($did['purchase']);
        self::assertTrue($did['buyDisabled']);
    }

    public function testAnAppThatMustBeUpdatedSellsNothing(): void
    {
        $did = $this->paywall(StoreKind::AppStore, null, [self::product(StoreKind::AppStore, null)], blocked: true);

        self::assertNull($did['purchase']);
        self::assertTrue($did['buyDisabled']);
    }

    /**
     * One coral button on the page: "Start my free trial" while the store offers the trial, else Subscribe
     */
    #[DataProvider('trials')]
    public function testSubscribeIsCoralOnlyWithoutTheTrial(bool $storeOffersIt, string $subscribe): void
    {
        $product = self::product(StoreKind::AppStore, null);
        $product['introOffer'] = $storeOffersIt ? ['type' => 'free_trial', 'period' => 'P1M', 'eligible' => true] : null;
        $did = $this->paywall(StoreKind::AppStore, null, [$product], trialEligible: true);

        self::assertSame($storeOffersIt, $did['trialShown']);
        self::assertSame($subscribe, $did['subscribe']);
        self::assertSame(['Subscribe', '€6.00 / month'], $did['subscribeWords']);
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function trials(): iterable
    {
        yield 'the store offers the trial' => [true, 'btn btn-outline-primary'];
        yield 'the store offers none' => [false, 'btn btn-primary'];
    }

    /**
     * @return array<string, null|string>
     */
    private static function product(StoreKind $store, null|int $percent): array
    {
        $isApple = $store === StoreKind::AppStore;

        return [
            'plan' => 'monthly',
            'productId' => ($isApple ? 'com.myspeedpuzzling.membership.monthly' : 'membership') . ($percent !== null ? '.d' . $percent : ''),
            'basePlanId' => $isApple ? null : 'monthly',
            'offerToken' => $isApple ? null : 'offer-' . ($percent ?? 0),
            'displayPrice' => $percent !== null ? '€4.80' : '€6.00',
            'price' => $percent !== null ? '4.80' : '6',
            'currency' => 'EUR',
            'period' => 'P1M',
        ];
    }

    /**
     * @param list<array<string, mixed>> $products
     * @return array{plans: list<null|list<string>>, buyDisabled: bool, trialShown: bool, subscribe: string, subscribeWords: list<string>, purchase: null|array<string, string>, messages: list<string>}
     */
    private function paywall(StoreKind $store, null|int $percent, array $products, bool $blocked = false, bool $trialEligible = false): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, dirname(__DIR__) . '/store-paywall-harness.js']);
        $process->setInput((string) json_encode([
            'store' => $store->value,
            'catalogue' => StoreMembershipCatalogue::forBridge($percent),
            'products' => $products,
            'blocked' => $blocked,
            'trialEligible' => $trialEligible,
        ]));
        $process->mustRun();

        /** @var array{plans: list<null|list<string>>, buyDisabled: bool, trialShown: bool, subscribe: string, subscribeWords: list<string>, purchase: null|array<string, string>, messages: list<string>} $did */
        $did = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $did;
    }
}
