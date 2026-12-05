<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\NativeNavTiming;

/**
 * Only plausible, whole-millisecond samples with known labels reach the log from the apps' navigation timing beacon
 * (NativeNavTimingController)
 */
final class NativeNavTimingTest extends TestCase
{
    public function testAVisitKeepsWhatWasMeasuredInWholeMilliseconds(): void
    {
        $timing = NativeNavTiming::fromSample(['kind' => 'visit', 'action' => 'restore', 'source' => 'tap', 'path' => '/en/hub', 'tap' => null, 'fetch' => 199.6, 'render' => 60, 'preview' => null, 'total' => 260.2, 'hidden' => 0]);

        self::assertNotNull($timing);
        self::assertSame('visit', $timing->kind);
        self::assertSame('restore', $timing->action);
        self::assertSame('tap', $timing->source);
        self::assertNull($timing->navigationType);
        self::assertSame('/en/hub', $timing->path);
        self::assertSame(['fetch_ms' => 200, 'render_ms' => 60, 'total_ms' => 260, 'hidden_ms' => 0], $timing->durations);
    }

    public function testAColdLoadKeepsItsMilestonesAfterTheFirstByte(): void
    {
        $timing = NativeNavTiming::fromSample(['kind' => 'cold', 'type' => 'reload', 'path' => '/en/hub', 'response' => 300, 'dom' => 250, 'fcp' => 800, 'hidden' => 600000]);

        self::assertNotNull($timing);
        self::assertSame('reload', $timing->navigationType);
        self::assertNull($timing->action);
        self::assertNull($timing->source);
        self::assertSame(['response_ms' => 300, 'fcp_ms' => 800, 'hidden_ms' => 60000], $timing->durations, 'Parsed before its first byte: a broken clock; hidden for minutes: capped');

        $prerender = NativeNavTiming::fromSample(['kind' => 'cold', 'type' => 'prerender', 'response' => 100]);
        self::assertNotNull($prerender);
        self::assertSame('other', $prerender->navigationType);
        self::assertSame('', $prerender->path);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusable(): iterable
    {
        yield 'no array' => ['visit'];
        yield 'an unknown kind' => [['kind' => 'paint', 'total' => 100]];
        yield 'an unknown action' => [['kind' => 'visit', 'action' => 'jump', 'total' => 100]];
        yield 'no total' => [['kind' => 'visit', 'action' => 'advance', 'fetch' => 100]];
        yield 'a total as text' => [['kind' => 'visit', 'action' => 'advance', 'total' => '100']];
        yield 'a negative total' => [['kind' => 'visit', 'action' => 'advance', 'total' => -1]];
        yield 'a phone asleep mid-visit' => [['kind' => 'visit', 'action' => 'advance', 'total' => 60001]];
        yield 'parts longer than the whole' => [['kind' => 'visit', 'action' => 'advance', 'tap' => 100, 'fetch' => 300, 'render' => 100, 'total' => 400]];
        yield 'a preview after the page' => [['kind' => 'visit', 'action' => 'advance', 'preview' => 500, 'total' => 400]];
        yield 'a cold load without its first byte' => [['kind' => 'cold', 'type' => 'navigate', 'dom' => 500]];
        yield 'an infinite first byte' => [['kind' => 'cold', 'response' => INF]];
    }

    #[DataProvider('unusable')]
    public function testUnusableSamplesAreDropped(mixed $sample): void
    {
        self::assertNull(NativeNavTiming::fromSample($sample));
    }

    public function testPartsMayExceedTheWholeByRoundingOnly(): void
    {
        self::assertNotNull(NativeNavTiming::fromSample(['kind' => 'visit', 'action' => 'advance', 'tap' => 101, 'fetch' => 200, 'render' => 102, 'total' => 400]));
    }

    public function testUnknownLabelsAndBadPathsAreNeutralised(): void
    {
        $timing = NativeNavTiming::fromSample(['kind' => 'visit', 'action' => 'advance', 'source' => '<script>', 'path' => 'https://evil.example/x', 'total' => 100]);

        self::assertNotNull($timing);
        self::assertSame('other', $timing->source);
        self::assertSame('', $timing->path);
        self::assertSame('', NativeNavTiming::fromSample(['kind' => 'visit', 'action' => 'advance', 'path' => '/' . str_repeat('a', 600), 'total' => 1])?->path);
    }

    public function testAReportKeepsAtMostTenUsableSamples(): void
    {
        $sample = ['kind' => 'visit', 'action' => 'advance', 'total' => 100];
        $samples = NativeNavTiming::listFromPayload(['samples' => ['garbage', ...array_fill(0, 12, $sample)]]);

        self::assertCount(9, $samples, 'The first 10 entries are read, the garbage one among them dropped');
        self::assertSame([], NativeNavTiming::listFromPayload(['samples' => ['a' => $sample]]));
        self::assertSame([], NativeNavTiming::listFromPayload(null));
        self::assertSame([], NativeNavTiming::listFromPayload(['samples' => 'x']));
    }
}
