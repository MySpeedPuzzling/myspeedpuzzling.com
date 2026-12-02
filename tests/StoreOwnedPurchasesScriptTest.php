<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The paywall attaches what the store account already owns (assets/store_owned_purchases.js, the `owned` of `connect`,
 * docs/features/mobile-apps/store-billing-bridge.md): each purchased item once per tab for half an hour - a reload, a
 * second visit or an answer that changes nothing never posts it again (no visit loop, no needless POSTs). Runs the real
 * module under node with a fake sessionStorage.
 */
final class StoreOwnedPurchasesScriptTest extends TestCase
{
    public function testAnApplePurchaseIsPostedOnceAcrossVisits(): void
    {
        $jws = self::jws(['originalTransactionId' => '2000000000000001', 'productId' => 'com.myspeedpuzzling.membership.monthly']);
        $renewed = self::jws(['originalTransactionId' => '2000000000000001', 'transactionId' => '2000000000000002']);

        $results = $this->runHarness([
            'store' => 'app_store',
            'owned' => [['productId' => 'com.myspeedpuzzling.membership.monthly', 'jws' => $jws]],
            'steps' => [
                ['op' => 'visit'],
                // The reload after an answer that did not make the player a member
                ['op' => 'visit'],
                // A renewal of the same chain is the same subscription
                ['op' => 'visit', 'owned' => [['productId' => 'com.myspeedpuzzling.membership.monthly', 'jws' => $renewed]]],
            ],
        ]);

        self::assertSame([[['jws' => $jws]], [], []], $results);
    }

    public function testAFailedAttachIsTriedAgainOnTheNextVisit(): void
    {
        // Our server answered 503 / the network dropped: exactly the purchase this recovery exists for
        $results = $this->runHarness([
            'store' => 'google_play',
            'owned' => [['productId' => 'membership', 'purchaseToken' => 'token-1', 'state' => 'purchased']],
            'steps' => [
                ['op' => 'visit', 'attachFails' => true],
                ['op' => 'visit'],
                // Answered (e.g. other_account) - not again
                ['op' => 'visit'],
            ],
        ]);

        $payload = ['purchaseToken' => 'token-1', 'productId' => 'membership'];
        self::assertSame([[$payload], [$payload], []], $results);
    }

    public function testAnItemIsTriedAgainOnlyAfterHalfAnHour(): void
    {
        $results = $this->runHarness([
            'store' => 'google_play',
            'owned' => [['productId' => 'membership', 'purchaseToken' => 'token-1', 'state' => 'purchased']],
            'steps' => [
                ['op' => 'visit'],
                ['op' => 'advance', 'ms' => 29 * 60 * 1000],
                ['op' => 'visit'],
                ['op' => 'advance', 'ms' => 2 * 60 * 1000],
                ['op' => 'visit'],
            ],
        ]);

        $payload = ['purchaseToken' => 'token-1', 'productId' => 'membership'];
        self::assertSame([[$payload], [], [$payload]], $results);
    }

    public function testOnlyPurchasedGoogleItemsAndNoDuplicates(): void
    {
        $results = $this->runHarness([
            'store' => 'google_play',
            'owned' => [
                ['productId' => 'membership', 'purchaseToken' => 'pending-token', 'state' => 'pending'],
                ['productId' => 'membership', 'purchaseToken' => 'token-1', 'state' => 'purchased'],
                ['productId' => 'membership', 'purchaseToken' => 'token-1', 'state' => 'purchased'],
                ['productId' => 'membership', 'purchaseToken' => ''],
                'garbage',
            ],
            'steps' => [['op' => 'visit']],
        ]);

        self::assertSame([[['purchaseToken' => 'token-1', 'productId' => 'membership']]], $results);
    }

    public function testNothingOwnedOrNoOwnedFieldPostsNothing(): void
    {
        $results = $this->runHarness([
            'store' => 'app_store',
            'owned' => null,
            'steps' => [['op' => 'visit'], ['op' => 'visit', 'owned' => []], ['op' => 'visit', 'store' => 'google_play', 'owned' => [['jws' => 'x.y.z']]]],
        ]);

        self::assertSame([[], [], []], $results);
    }

    public function testWithoutStorageEachVisitStillPostsOnlyOnce(): void
    {
        // Private mode / blocked site data: the ledger lives in memory for that page only
        $results = $this->runHarness([
            'store' => 'google_play',
            'owned' => [['productId' => 'membership', 'purchaseToken' => 'token-1']],
            'steps' => [['op' => 'visit', 'throwing' => true]],
        ]);

        self::assertSame([[['purchaseToken' => 'token-1', 'productId' => 'membership']]], $results);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function jws(array $payload): string
    {
        $encode = static fn (string $part): string => rtrim(strtr(base64_encode($part), '+/', '-_'), '=');

        return $encode('{"alg":"ES256"}') . '.' . $encode(json_encode($payload, JSON_THROW_ON_ERROR)) . '.signature';
    }

    /**
     * @param array<string, mixed> $input
     * @return list<mixed>
     */
    private function runHarness(array $input): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/store-owned-purchases-harness.mjs']);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<mixed> $results */
        $results = json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);

        return $results;
    }
}
