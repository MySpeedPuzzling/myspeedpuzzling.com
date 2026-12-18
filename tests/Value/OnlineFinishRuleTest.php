<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineFinishRule;
use SpeedPuzzling\Web\Value\OnlineFinishTap;

/**
 * The finish rule (docs/features/online-competitions/venue.md §4) against the cases its JavaScript twin
 * (assets/online/compete_flow.js finishOf(), tests/online-finish-rule-harness.mjs) is pinned against too:
 * tests/fixtures/online-finish-cases.json.
 */
final class OnlineFinishRuleTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        /** @var array{cases: list<array<string, mixed>>} $fixture */
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/online-finish-cases.json'), true, flags: JSON_THROW_ON_ERROR);

        foreach ($fixture['cases'] as $case) {
            assert(is_string($case['name']));

            yield $case['name'] => [$case];
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testCase(array $case): void
    {
        /** @var list<array{id: string, device: string, momentMs: int, arrivalMs: null|int, undone?: bool, continued?: bool, takenBackAtMs?: int}> $rows */
        $rows = $case['taps'];
        $taps = array_map(static fn (array $tap): OnlineFinishTap => new OnlineFinishTap(
            eventId: $tap['id'],
            deviceId: $tap['device'],
            momentMs: $tap['momentMs'],
            arrivalMs: $tap['arrivalMs'],
            undone: $tap['undone'] ?? false,
            continued: $tap['continued'] ?? false,
            takenBackAtMs: $tap['takenBackAtMs'] ?? null,
        ), $rows);
        $confirmed = is_int($case['confirmedMomentMs'] ?? null) ? $case['confirmedMomentMs'] : null;
        $fromMs = is_int($case['fromMs'] ?? null) ? $case['fromMs'] : null;
        /** @var array{page: null|array{id: string, momentMs: int, lastMomentMs: int}, review: null|array{id: string, momentMs: int}, earlierElsewhere: list<string>, countingFinishes: int, continuedMomentsMs?: list<int>} $expect */
        $expect = $case['expect'];

        $page = OnlineFinishRule::of($taps, keepPuzzlingTakesBack: true, confirmedMomentMs: $confirmed, fromMs: $fromMs);
        $review = OnlineFinishRule::of($taps, keepPuzzlingTakesBack: false, confirmedMomentMs: $confirmed, fromMs: $fromMs);

        if ($expect['page'] === null) {
            self::assertNull($page->finish, 'page');
        } else {
            self::assertNotNull($page->finish, 'page');
            self::assertSame($expect['page']['id'], $page->finish->eventId, 'page');
            self::assertSame($expect['page']['momentMs'], $page->finish->momentMs, 'page');
            self::assertSame($expect['page']['lastMomentMs'], $page->finish->lastMomentMs, 'page');
        }

        if ($expect['review'] === null) {
            self::assertNull($review->finish, 'review');
        } else {
            self::assertNotNull($review->finish, 'review');
            self::assertSame($expect['review']['id'], $review->finish->eventId, 'review');
            self::assertSame($expect['review']['momentMs'], $review->finish->momentMs, 'review');
        }

        self::assertSame($expect['earlierElsewhere'], $review->earlierElsewhere);
        self::assertSame($expect['countingFinishes'], $page->countingFinishes);
        self::assertSame($expect['continuedMomentsMs'] ?? [], $page->continuedMomentsMs);
        // What a result recorded by itself never stands on: every finish continued from, and every undone one
        self::assertSame([], array_values(array_diff($page->continuedMomentsMs, $page->takenBackMomentsMs)));
        self::assertSame([], array_values(array_diff(array_column(array_filter($rows, static fn (array $tap): bool => ($tap['undone'] ?? false) && ($fromMs === null || $tap['momentMs'] >= $fromMs)), 'momentMs'), $page->takenBackMomentsMs)));
        self::assertNotContains($page->finish?->momentMs, $page->takenBackMomentsMs);
    }

    public function testTapsComeFromTheStoredEventsOfAnyDevice(): void
    {
        $events = [
            self::event('0198a000-0000-7000-8000-000000000001', OnlineEventType::FinishButton, 'A', 100000, 100100),
            self::event('0198a000-0000-7000-8000-000000000002', OnlineEventType::FinishButton, 'B', 102000, 102100),
            // B takes back A's tap - the whole finish goes
            self::event('0198a000-0000-7000-8000-000000000003', OnlineEventType::FinishButtonUndone, 'B', 104000, 104100, ['eventId' => '0198A000-0000-7000-8000-000000000001']),
            self::event('0198a000-0000-7000-8000-000000000004', OnlineEventType::FinishButton, 'A', 300000, 300100),
            self::event('0198a000-0000-7000-8000-000000000005', OnlineEventType::FinishButtonContinued, 'A', 320000, 320100, ['eventId' => '0198a000-0000-7000-8000-000000000004']),
        ];

        $taps = OnlineFinishRule::tapsFromEvents($events);

        self::assertCount(3, $taps);
        self::assertTrue($taps[0]->undone);
        self::assertFalse($taps[1]->undone);
        self::assertTrue($taps[2]->continued);
        self::assertSame(100100, $taps[0]->arrivalMs);
        self::assertNull(OnlineFinishRule::of($taps, true)->finish);
        self::assertSame('0198a000-0000-7000-8000-000000000004', OnlineFinishRule::of($taps, false)->finish?->eventId);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{id: string, type: string, device_id: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>}
     */
    private static function event(string $id, OnlineEventType $type, string $device, int $clientMs, int $receivedAtMs, array $payload = []): array
    {
        return ['id' => $id, 'type' => $type->value, 'device_id' => $device, 'client_ms' => $clientMs, 'received_at_ms' => $receivedAtMs, 'payload' => $payload];
    }
}
