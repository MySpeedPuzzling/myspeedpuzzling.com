<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\NightStartTime;

/**
 * The start times the hint under a round's start asks about (0:00-6:59) and the texts it fills in - the same cases the
 * browser's twin reads (tests/fixtures/start-time-hint-cases.json, StartTimeHintScriptTest).
 */
final class NightStartTimeTest extends TestCase
{
    /**
     * @param null|array{time: string, hour12: string, afternoon: string} $night
     */
    #[DataProvider('cases')]
    public function testReadsTheStartLikeTheBrowser(string $value, null|array $night): void
    {
        $read = NightStartTime::of($value);

        self::assertSame($night, $read === null ? null : ['time' => $read->time, 'hour12' => $read->hour12, 'afternoon' => $read->afternoon]);
    }

    public function testNoValueIsNoNight(): void
    {
        self::assertNull(NightStartTime::of(null));
    }

    /**
     * @return iterable<string, array{string, null|array{time: string, hour12: string, afternoon: string}}>
     */
    public static function cases(): iterable
    {
        /** @var list<array{value: string, night: null|array{time: string, hour12: string, afternoon: string}}> $cases */
        $cases = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/start-time-hint-cases.json'), true, flags: JSON_THROW_ON_ERROR);

        foreach ($cases as $case) {
            yield '"' . $case['value'] . '"' => [$case['value'], $case['night']];
        }
    }
}
