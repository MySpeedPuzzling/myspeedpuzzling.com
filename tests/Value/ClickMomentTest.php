<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\ClickMoment;

/**
 * The moment of a press as the page says it (`clicked_at`) is believed only within a strict bound - anything else is the
 * server's own time (docs/features/online-competitions/start-precision.md).
 */
final class ClickMomentTest extends TestCase
{
    /**
     * @return iterable<string, array{null|string, string}>
     */
    public static function clicks(): iterable
    {
        $now = (int) new DateTimeImmutable('2026-11-10T18:00:07Z')->format('Uv');

        yield 'a slow request' => [(string) ($now - 1_750), '18:00:05.250'];
        yield 'the oldest one believed' => [(string) ($now - 5_000), '18:00:02.000'];
        yield 'too old' => [(string) ($now - 5_001), '18:00:07.000'];
        yield 'in the future' => [(string) ($now + 1), '18:00:07.000'];
        yield 'missing' => [null, '18:00:07.000'];
        yield 'empty' => ['', '18:00:07.000'];
        yield 'seconds, not milliseconds' => [substr((string) $now, 0, 10), '18:00:07.000'];
        yield 'not a number' => ['-100000000000', '18:00:07.000'];
    }

    #[DataProvider('clicks')]
    public function testAClickIsBelievedOnlyJustBeforeNow(null|string $clickedAt, string $expected): void
    {
        self::assertSame($expected, ClickMoment::trusted($clickedAt, new DateTimeImmutable('2026-11-10T18:00:07Z'))->format('H:i:s.v'));
    }
}
