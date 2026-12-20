<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Value\OnlineEventSigns;

/**
 * Whose silence it was (OnlineEventSigns, venue.md §2.6 "A guest who is gone") - the same scenarios against the double in
 * the process and against the Lua scripts in a real Redis. Moments are seconds.
 */
trait PersonSilenceScenarios
{
    private const int SILENCE_AT = 1_792_000_000_000;

    abstract private function presence(): OnlinePresence;

    public function testThePersonsLastSilenceIsKept(): void
    {
        self::assertNull($this->person('a'));
        self::assertSame([], $this->presence()->lastSeenOfPeople('event-1', [])->people);

        $this->beat('a', 0);
        self::assertSame(['lastMs' => self::at(0), 'gap' => null], $this->person('a'));
        // As long as a page may be silent; then the phone is away for longer, but a tablet is there
        $this->othersBeat(15, 60);
        $this->beat('a', 62);
        $this->othersBeat(75, 90);
        $this->beat('a', 100, 'tablet');
        $this->othersBeat(105, 150);
        $this->beat('a', 160, 'tablet');
        $this->beat('a', 170);
        self::assertSame(['lastMs' => self::at(170), 'gap' => null], $this->person('a'));

        $this->othersBeat(180, 225);
        self::assertSame(['lastMs' => self::at(170), 'gap' => null], $this->person('a'), 'somebody else is nothing to them');
        $this->presence()->seen('EVENT-1', 'PERSON-A', 'laptop', self::at(232) + 1);
        $this->beat('a', 247);
        self::assertSame(['lastMs' => self::at(247), 'gap' => [self::at(170), self::at(232) + 1]], $this->person('a'), 'known also while they stay');
        self::assertCount(3, $this->presence()->devicesOfPeople('event-1', ['person-a'])['person-a'] ?? []);
        self::assertSame(['person-a', 'person-b'], array_keys($this->presence()->devicesOfPeople('event-1', ['person-a', 'person-b'])));

        // Our own silence later does not cover it
        $this->beat('a', 400);
        self::assertSame([self::at(170), self::at(232) + 1], $this->person('a')['gap'] ?? null);
    }

    public function testASilenceOfEverybodyIsNobodys(): void
    {
        $this->beat('a', 0);
        $this->beat('b', 10);
        // ... and one after the other for the seconds they have to come back
        $this->beat('b', 100);
        $this->beat('a', 100 + 62);

        self::assertNull($this->person('a')['gap'] ?? null);
        self::assertSame(self::at(0), $this->presence()->devicesOfPeople('event-1', ['person-a'])['person-a']['phone']['sinceMs'] ?? null, 'the device stayed');
        self::assertSame([[self::at(10), self::at(100)]], array_slice($this->signs()->outages, 0, 1));
    }

    public function testAfterAnOutageAPersonIsMissedLikeBefore(): void
    {
        $this->beat('a', 0);
        $this->beat('b', 10);
        $this->othersBeat(100, 160);
        self::assertFalse($this->signs()->isGone(self::at(0), self::at(162)));
        self::assertTrue($this->signs()->isGone(self::at(0), self::at(163)));

        $this->beat('a', 163);
        self::assertSame([self::at(0), self::at(163)], $this->person('a')['gap'] ?? null);
        self::assertSame(self::at(163), $this->presence()->devicesOfPeople('event-1', ['person-a'])['person-a']['phone']['sinceMs'] ?? null);
    }

    public function testWhoWasGoneBeforeAnOutageStaysGone(): void
    {
        $this->beat('a', 0);
        $this->othersBeat(10, 70);
        $this->beat('a', 200);

        self::assertSame([self::at(0), self::at(200)], $this->person('a')['gap'] ?? null);
    }

    public function testEveryOutageCounts(): void
    {
        $this->beat('a', 0);

        // Twelve of them, more than are kept apart: 40 s of nothing, one beat of somebody else
        for ($outage = 1; $outage <= 12; $outage++) {
            $this->beat('b', $outage * 40);
        }

        self::assertCount(OnlineEventSigns::MAX_OUTAGES, $this->signs()->outages);
        $this->beat('a', 12 * 40 + 20);
        self::assertNull($this->person('a')['gap'] ?? null);
    }

    public function testTheHostsConsoleCountsForTheOnlyPerson(): void
    {
        $this->beat('a', 0);

        foreach ([20, 40, 60, 80] as $second) {
            $this->presence()->hostsLooked('Event-1', self::at($second));
        }

        self::assertSame([], $this->signs()->outages);
        self::assertSame(self::at(80), $this->signs()->aliveMs);
        $this->beat('a', 81);
        self::assertSame([self::at(0), self::at(81)], $this->person('a')['gap'] ?? null);
    }

    public function testTheHostsConsoleSaysNothingWhileTwoWereBeating(): void
    {
        $this->beat('a', 0);
        $this->beat('b', 10);

        foreach ([20, 40, 60, 72] as $second) {
            $this->presence()->hostsLooked('event-1', self::at($second));
        }

        self::assertSame(self::at(10), $this->signs()->aliveMs);
        $this->beat('a', 81);
        self::assertNull($this->person('a')['gap'] ?? null);

        // Person b is gone: a alone is left
        $this->presence()->hostsLooked('event-1', self::at(85));
        self::assertSame(self::at(85), $this->signs()->aliveMs);
    }

    /**
     * Both phones went within the same minute and nobody else is there: once neither beats any more, the console is the
     * sign - the silence before it counts as ours, so they have the full time from then on to come back
     */
    public function testTheHostsConsoleCountsOnceNobodyBeatsAnyMore(): void
    {
        $this->beat('a', 0);
        $this->beat('b', 10);
        $this->presence()->hostsLooked('event-1', self::at(72));
        self::assertSame(self::at(10), $this->signs()->aliveMs);

        foreach ([73, 93, 113, 133, 136] as $second) {
            $this->presence()->hostsLooked('event-1', self::at($second));
        }

        self::assertSame(self::at(136), $this->signs()->aliveMs);
        self::assertSame([[self::at(10), self::at(73)]], $this->signs()->outages);
        self::assertFalse($this->signs()->isGone(self::at(0), self::at(135)));
        self::assertTrue($this->signs()->isGone(self::at(0), self::at(136)));

        // Only the heartbeats were stuck: whoever is back in that time was there all along
        $this->beat('b', 135);
        self::assertNull($this->person('b')['gap'] ?? null);
    }

    public function testARecordThatJustBeganKnowsNothingOfBefore(): void
    {
        $this->beat('b', 1000);
        $signs = $this->signs();

        self::assertSame(self::at(1000), $signs->sinceMs);
        self::assertFalse($signs->isGone(self::at(0), self::at(1062)));
        self::assertTrue($signs->isGone(self::at(0), self::at(1063)));
    }

    private function beat(string $person, int $second, string $device = 'phone'): void
    {
        $this->presence()->seen('event-1', 'person-' . $person, $device, self::at($second));
    }

    private function othersBeat(int $from, int $until): void
    {
        for ($second = $from; $second <= $until; $second += 15) {
            $this->beat('b', $second);
        }
    }

    /**
     * @return null|array{lastMs: int, gap: null|array{int, int}}
     */
    private function person(string $person): null|array
    {
        return $this->presence()->lastSeenOfPeople('Event-1', ['Person-' . $person, 'nobody'])->people['person-' . $person] ?? null;
    }

    private function signs(): OnlineEventSigns
    {
        return $this->presence()->lastSeenOfPeople('event-1', ['person-a'])->signs;
    }

    private static function at(int $second): int
    {
        return self::SILENCE_AT + $second * 1000;
    }
}
