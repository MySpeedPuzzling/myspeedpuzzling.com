<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\TypedClockTime;

/**
 * A start time as people type it (the browser reads the same cases: DatePickerScriptTest)
 */
final class TypedClockTimeTest extends TestCase
{
    public function testWhatPeopleTypeIsReadAsHoursAndMinutes(): void
    {
        /** @var list<array{typed: string, time: null|string}> $cases */
        $cases = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/typed-clock-time-cases.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertNull(TypedClockTime::normalize(null));
        self::assertSame($cases, array_map(static fn (array $case): array => ['typed' => $case['typed'], 'time' => TypedClockTime::normalize($case['typed'])], $cases));
    }
}
