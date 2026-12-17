<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;

final class LeaguePuzzlePlanWeekLabelsTest extends TestCase
{
    public function testTheWeeksStandInTheSeasonsOrderAndARowOfThemIsOneSpan(): void
    {
        $weeks = [];

        foreach ([1 => null, 2 => null, 3 => null, 4 => null, 5 => 'Grand finale'] as $position => $name) {
            $weeks['week-' . $position] = ['position' => $position, 'name' => $name, 'startsOn' => null];
        }

        $plan = new LeaguePuzzlePlan('league', 'League', 'duo', [], $weeks, true, true, [], [], [], []);

        self::assertSame([
            ['name' => null, 'position' => '1'],
            ['name' => null, 'position' => '4'],
            ['name' => 'Grand finale', 'position' => '5'],
        ], $plan->weekLabels(['week-5', 'week-4', 'week-1', 'gone']));
        self::assertSame([['name' => null, 'position' => '1-3']], $plan->weekLabels(['week-3', 'week-1', 'week-2']));
    }
}
