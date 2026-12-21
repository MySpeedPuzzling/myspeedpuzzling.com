<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\LiveEventRoundTime;
use SpeedPuzzling\Web\Value\LiveEventWhen;

/**
 * "Your event is live" - the time words (docs/features/live-event-shortcut.md "When it starts"). The case table is
 * shared with the browser twin (LiveEventPillScriptTest runs the same file through assets/live_event_when.js).
 */
final class LiveEventWhenTest extends TestCase
{
    private const string CASES = __DIR__ . '/../fixtures/live-event-when-cases.json';

    /**
     * @param list<array{0: int, 1: int}> $windows
     * @param array{0: string, 1: string, 2: null|int, 3: null|int, 4: null|int} $expected
     */
    #[DataProvider('oneEventCases')]
    public function testOneEvent(array $windows, int $now, array $expected): void
    {
        self::assertSame($expected, self::flat(LiveEventWhen::of($windows, $now)));
    }

    /**
     * @param list<list<array{0: int, 1: int}>> $events
     * @param array{0: string, 1: string, 2: null|int, 3: null|int, 4: null|int} $expected
     */
    #[DataProvider('manyEventsCases')]
    public function testSeveralEvents(array $events, int $now, array $expected): void
    {
        $whens = array_map(static fn (array $windows): LiveEventWhen => LiveEventWhen::of($windows, $now), $events);

        self::assertSame($expected, self::flat(LiveEventWhen::ofMany($whens, $now)));
    }

    /**
     * @return iterable<string, array{list<array{0: int, 1: int}>, int, array{0: string, 1: string, 2: null|int, 3: null|int, 4: null|int}}>
     */
    public static function oneEventCases(): iterable
    {
        foreach (self::cases()['one'] as $case) {
            yield $case['name'] => [$case['windows'], $case['at'], $case['expect']];
        }
    }

    /**
     * @return iterable<string, array{list<list<array{0: int, 1: int}>>, int, array{0: string, 1: string, 2: null|int, 3: null|int, 4: null|int}}>
     */
    public static function manyEventsCases(): iterable
    {
        foreach (self::cases()['many'] as $case) {
            yield $case['name'] => [$case['events'], $case['at'], $case['expect']];
        }
    }

    public function testTodaysWindows(): void
    {
        $at = static fn (string $utc): int => new DateTimeImmutable($utc . ' UTC')->getTimestamp();
        $now = new DateTimeImmutable('2026-10-14 12:00:00 UTC');

        $rounds = [
            // With a limit: its minutes
            new LiveEventRoundTime($at('2026-10-14 08:00'), 'Europe/Prague', 90),
            // Without: 2 h, cut by the next round of the event
            new LiveEventRoundTime($at('2026-10-14 13:00'), 'Europe/Prague', null),
            new LiveEventRoundTime($at('2026-10-14 14:00'), 'Europe/Prague', null),
            // Without (a limit of 0 counts as none): 2 h, the next start (22:30) is later
            new LiveEventRoundTime($at('2026-10-14 20:00'), 'Europe/Prague', 0),
            // 00:30 on the 15th in Prague: not one of today's
            new LiveEventRoundTime($at('2026-10-14 22:30'), 'Europe/Prague', 60),
        ];

        self::assertSame([
            [$at('2026-10-14 08:00'), $at('2026-10-14 09:30')],
            [$at('2026-10-14 13:00'), $at('2026-10-14 14:00')],
            [$at('2026-10-14 14:00'), $at('2026-10-14 16:00')],
            [$at('2026-10-14 20:00'), $at('2026-10-14 22:00')],
        ], LiveEventWhen::windowsOn($rounds, $now));

        // A round's day is read in its own zone: 23:30 in Kiritimati on the 15th is today there at 12:00 UTC on the 14th
        self::assertSame(
            [[$at('2026-10-15 09:30'), $at('2026-10-15 10:30')]],
            LiveEventWhen::windowsOn([new LiveEventRoundTime($at('2026-10-15 09:30'), 'Pacific/Kiritimati', 60)], $now),
        );
        self::assertSame([], LiveEventWhen::windowsOn([new LiveEventRoundTime($at('2026-10-14 09:30'), 'Pacific/Kiritimati', 60)], $now));

        // Past midnight in Prague (UTC+2): yesterday's round is one of today's while its window runs, then not at all
        $lateNoLimit = [new LiveEventRoundTime($at('2026-10-13 21:00'), 'Europe/Prague', null)];
        $lateWithLimit = [new LiveEventRoundTime($at('2026-10-13 21:30'), 'Europe/Prague', 60)];
        $five = new DateTimeImmutable('2026-10-13 22:05:00 UTC');
        $oneOhFive = new DateTimeImmutable('2026-10-13 23:05:00 UTC');
        self::assertSame([[$at('2026-10-13 21:00'), $at('2026-10-13 23:00')]], LiveEventWhen::windowsOn($lateNoLimit, $five), '23:00 no limit at 00:05');
        self::assertSame([], LiveEventWhen::windowsOn($lateNoLimit, $oneOhFive), '23:00 no limit at 01:05');
        self::assertSame([[$at('2026-10-13 21:30'), $at('2026-10-13 22:30')]], LiveEventWhen::windowsOn($lateWithLimit, $five), '23:30 + 60 min at 00:05');
        self::assertSame([], LiveEventWhen::windowsOn($lateWithLimit, $oneOhFive), '23:30 + 60 min at 01:05');
    }

    public function testDotsAndParameters(): void
    {
        self::assertSame(LiveEventWhen::DOT_LIVE, LiveEventWhen::of([[0, 100]], 50)->dot());
        self::assertSame(LiveEventWhen::DOT_UPCOMING, LiveEventWhen::of([[100, 200]], 0)->dot());
        self::assertSame(LiveEventWhen::DOT_UPCOMING, LiveEventWhen::of([[0, 100], [300, 400]], 200)->dot());
        self::assertSame(LiveEventWhen::DOT_TODAY, LiveEventWhen::of([[0, 100]], 200)->dot());
        self::assertSame(LiveEventWhen::DOT_TODAY, LiveEventWhen::of([], 0)->dot());
        self::assertSame(['%hours%' => 2, '%minutes%' => 30], LiveEventWhen::of([[9000, 9100]], 0)->parameters());
        self::assertSame([], LiveEventWhen::of([], 0)->parameters());
    }

    /**
     * @return array{0: string, 1: string, 2: null|int, 3: null|int, 4: null|int}
     */
    private static function flat(LiveEventWhen $when): array
    {
        return [$when->state, $when->key, $when->hours, $when->minutes, $when->nextStart];
    }

    /**
     * @return array{one: list<array{name: string, windows: list<array{0: int, 1: int}>, at: int, expect: array{0: string, 1: string, 2: null|int, 3: null|int, 4: null|int}}>, many: list<array{name: string, events: list<list<array{0: int, 1: int}>>, at: int, expect: array{0: string, 1: string, 2: null|int, 3: null|int, 4: null|int}}>}
     */
    private static function cases(): array
    {
        /** @var array{one: list<array{name: string, windows: list<array{0: int, 1: int}>, at: int, expect: array{0: string, 1: string, 2: null|int, 3: null|int, 4: null|int}}>, many: list<array{name: string, events: list<list<array{0: int, 1: int}>>, at: int, expect: array{0: string, 1: string, 2: null|int, 3: null|int, 4: null|int}}>} $cases */
        $cases = json_decode((string) file_get_contents(self::CASES), true, flags: JSON_THROW_ON_ERROR);

        return $cases;
    }
}
