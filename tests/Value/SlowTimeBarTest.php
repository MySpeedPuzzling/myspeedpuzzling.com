<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\SlowTimeBar;
use SpeedPuzzling\Web\Value\SuspiciousTimeReason;
use SpeedPuzzling\Web\Value\SuspiciousTimeReasonCode;

final class SlowTimeBarTest extends TestCase
{
    /**
     * @return iterable<string, array{SuspiciousTimeReasonCode, null|float, float, bool}>
     */
    public static function bars(): iterable
    {
        yield 'prediction' => [SuspiciousTimeReasonCode::SlowerThanPredicted, null, 3.0, false];
        yield 'usual time' => [SuspiciousTimeReasonCode::SlowerThanUsual, null, 5.0, false];
        yield 'what most take' => [SuspiciousTimeReasonCode::BelowSlowFloor, null, 10.0, false];
        yield 'a hard puzzle' => [SuspiciousTimeReasonCode::SlowerThanUsual, 9.0, 9.0, true];
        yield 'a threshold below the rule changes nothing' => [SuspiciousTimeReasonCode::BelowSlowFloor, 9.0, 10.0, false];
    }

    #[DataProvider('bars')]
    public function testTheBarOfTheRuleOrThePuzzlesHigherOne(SuspiciousTimeReasonCode $trigger, null|float $threshold, float $times, bool $own): void
    {
        $setAt = new DateTimeImmutable('2026-12-12 10:00:00');
        $bar = SlowTimeBar::inForce(
            [new SuspiciousTimeReason($trigger, []), new SuspiciousTimeReason(SuspiciousTimeReasonCode::IncludesBreaks, [])],
            $threshold,
            $threshold !== null ? $setAt : null,
        );

        self::assertNotNull($bar);
        self::assertSame($times, $bar->times);
        self::assertSame($own, $bar->isThePuzzlesOwn());
        self::assertSame($own ? $setAt : null, $bar->setAt);
    }

    public function testATimeNoSlowRuleRaisedHasNone(): void
    {
        self::assertNull(SlowTimeBar::inForce([new SuspiciousTimeReason(SuspiciousTimeReasonCode::FasterThanUsual, [])], 9.0, new DateTimeImmutable('2026-12-12')));
        self::assertNull(SlowTimeBar::inForce([], null, null));
    }
}
