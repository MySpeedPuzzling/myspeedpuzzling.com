<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Revenue;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\Revenue\GetRevenueDashboard;
use SpeedPuzzling\Web\Services\Revenue\RevenueNumbers;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\Revenue\RevenuePeriod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * docs/features/revenue.md "One answer": a sync that writes while the page is being counted never leaves a half of it old
 */
final class RevenueNumbersTest extends KernelTestCase
{
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testAPageIsNeverHalfFromBeforeAWrite(): void
    {
        $this->paid(20000);
        $asked = 0;
        $cache = $this->cacheWithAWriteBeforeThePeriod(function (int $time) use (&$asked): void {
            $asked = $time;

            if ($time === 1) {
                $this->paid(20000);
            }
        });

        [$now, $ofPeriod] = $this->numbers($cache)->of(RevenuePeriod::ThisMonth, TestClock::now()->modify('first day of this month'), TestClock::now()->setTime(0, 0));

        self::assertSame(400, $ofPeriod->revenue->total);
        self::assertSame($ofPeriod->revenue->total, array_last($now->months)?->revenue->total, 'the card and the months');
        self::assertSame(2, $asked, 'counted again once');
    }

    public function testASyncThatKeepsWritingHoldsNoPageUp(): void
    {
        $asked = 0;
        $cache = $this->cacheWithAWriteBeforeThePeriod(function (int $time) use (&$asked): void {
            $asked = $time;
            $this->paid(20000);
        });

        $this->numbers($cache)->of(RevenuePeriod::Today, TestClock::now()->modify('first day of this month'), TestClock::now()->setTime(0, 0));

        self::assertSame(3, $asked);
    }

    private function numbers(CacheInterface $cache): RevenueNumbers
    {
        return new RevenueNumbers(self::getContainer()->get(GetRevenueDashboard::class), $cache, new MockClock(TestClock::now()));
    }

    /**
     * @param \Closure(int): void $write
     */
    private function cacheWithAWriteBeforeThePeriod(\Closure $write): CacheInterface
    {
        return new class ($write) implements CacheInterface {
            private int $asked = 0;

            private readonly ArrayAdapter $kept;

            /**
             * @param \Closure(int): void $write
             */
            public function __construct(private readonly \Closure $write)
            {
                $this->kept = new ArrayAdapter();
            }

            /**
             * @param null|array<mixed> $metadata
             */
            public function get(string $key, callable $callback, null|float $beta = null, null|array &$metadata = null): mixed
            {
                if (str_starts_with($key, 'revenue_period_')) {
                    ($this->write)(++$this->asked);
                }

                return $this->kept->get($key, $callback, $beta, $metadata);
            }

            public function delete(string $key): bool
            {
                return $this->kept->delete($key);
            }
        };
    }

    private function paid(int $amount): void
    {
        $this->database->insert('revenue_payment', [
            'id' => Uuid::uuid7()->toString(),
            'external_id' => 'txn_' . Uuid::uuid7()->toString(),
            'source' => 'stripe',
            'platform' => 'web',
            'kind' => 'voucher',
            'paid_at' => TestClock::sqlParameter(),
            'amount' => $amount,
            'currency' => 'CZK',
            'amount_czk' => $amount,
            'tax_czk' => 0,
            'fee_czk' => 0,
            'recorded_at' => TestClock::sqlParameter(),
        ]);
    }
}
