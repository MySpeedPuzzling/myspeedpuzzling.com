<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\SignedNumber;
use Symfony\Component\Finder\Finder;

final class SignedNumberTest extends TestCase
{
    #[TestWith([12, '+12'])]
    #[TestWith([0, '+0'])]
    #[TestWith([-3, "\u{2212}3"])]
    public function testAChangeHasItsSign(int $number, string $written): void
    {
        self::assertSame($written, SignedNumber::format($number));
    }

    /**
     * `sprintf('%+d')` puts a hyphen before a number below zero, and only the charts write such numbers in PHP
     */
    public function testNoChartWritesAHyphenForAMinus(): void
    {
        $charts = new Finder()->files()->in(__DIR__ . '/../../src/Services')->name('/Charts?Factory\.php$/');
        self::assertGreaterThan(5, $charts->count());

        foreach ($charts as $chart) {
            self::assertStringNotContainsString("'%+", $chart->getContents(), $chart->getRelativePathname());
        }
    }
}
