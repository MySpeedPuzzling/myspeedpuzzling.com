<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/event-day-hint.md - the real controller of "When was it?" (assets/controllers/event_day_hint_controller.js,
 * real Stimulus) in jsdom (tests/event-day-hint-harness.mjs): what the form shows as the endpoint answers, that "Use"
 * sets the date (through flatpickr, with its change event) and that nothing in it ever submits the form or fails it.
 * What the server answers is EventDayHintTest and SolvingTimeEventDayHintControllerTest.
 */
final class EventDayHintScriptTest extends TestCase
{
    private const string HINT_TEXT = 'Hazel Grove Open was on 24 Oct 2026. Did you solve it that day?';

    public function testNothingIsAskedBeforeAnEventIsPicked(): void
    {
        ['idle' => $idle] = $this->scenarios(['idle']);

        self::assertSame(0, $idle['calls']);
        self::assertNull($idle['text']);
    }

    public function testPickingTheEventAsksWithTheFormsFieldsAndShowsTheLine(): void
    {
        ['shown' => $shown] = $this->scenarios(['shown']);

        self::assertSame(1, $shown['calls']);
        self::assertSame('/en/solving-time-event-day-hint?competition=018d0004-0000-0000-0000-000000000001&puzzle=018d0003-0000-0000-0000-000000000005&date=11.12.2026&people=0&tz=UTC', $shown['firstCall']);
        self::assertSame(self::HINT_TEXT, $shown['text']);
        self::assertSame(['Use 24 Oct 2026', 'Keep my date'], $shown['buttons']);
        self::assertSame(['button', 'button'], $shown['buttonTypes'], 'A button of the line must never submit the form.');
        self::assertSame(0, $shown['submits']);
    }

    public function testUseSetsTheDateAndTheLineGoes(): void
    {
        ['useDay' => $flatpickr, 'useDayPlainInput' => $plain] = $this->scenarios(['useDay', 'useDayPlainInput']);

        self::assertSame('24.10.2026', $flatpickr['date']);
        self::assertTrue($flatpickr['triggered'], 'flatpickr fires the change, so the other checks follow the new day.');
        self::assertSame(2, $flatpickr['calls'], 'The new day is asked once more (the server answers null for it).');
        self::assertNull($flatpickr['text']);
        self::assertSame(0, $flatpickr['submits']);

        self::assertSame('24.10.2026', $plain['date'], 'Without flatpickr the plain input gets the day.');
        self::assertNull($plain['text']);
    }

    /**
     * The real flatpickr. Over New Year its month list is rebuilt, which the device's own picker on a phone does not have: "Use"
     * threw there and the result kept the wrong day (January 2027)
     */
    public function testUseSetsTheDayInAnotherYearToo(): void
    {
        ['realPicker' => $real] = $this->scenarios(['realPicker']);
        self::assertCount(8, $real);

        foreach (array_keys($real) as $case) {
            $used = self::part($real, (string) $case);
            $refused = str_contains((string) $case, 'refused');
            $phone = str_starts_with((string) $case, 'phone');

            self::assertSame([], $used['thrown'], (string) $case);
            self::assertSame($refused ? '01.01.2027' : '24.10.2026', $used['date'], (string) $case);
            self::assertSame(match (true) {
                $phone => $refused ? '2027-01-01' : '2026-10-24',
                default => $refused ? '1 Jan 2027' : '24 Oct 2026',
            }, $used['shown'], $case . ': what the player sees');
            self::assertSame($phone ? null : ($refused ? 'January 2027' : 'October 2026'), $used['calendar'], $case . ': the month the calendar opens on');
            self::assertSame($phone ? null : true, $used['clearable'], $case . ': our × stands by a day');
            self::assertSame(['change' => 1, 'input' => 1], $used['fired'], $case . ': the other checks hear it once');
            // The refused day is the day asked about already
            self::assertSame($refused ? 1 : 2, $used['calls'], (string) $case);
            self::assertNull($used['text'], $case . ': the question does not come back');
            self::assertSame(0, $used['submits'], (string) $case);
        }
    }

    public function testKeepMyDateHidesItForThisEventPuzzleAndDay(): void
    {
        ['keep' => $keep] = $this->scenarios(['keep']);

        $kept = self::part($keep, 'kept');
        $again = self::part($keep, 'again');

        self::assertNull($kept['text']);
        self::assertSame('11.12.2026', $kept['date']);
        self::assertNull($again['text'], 'The same answer is not offered again after "Keep my date".');
        self::assertSame('11.12.2026', $again['date']);
    }

    public function testAChangeElsewhereAsksNothingNewAndANewDayAsksAgain(): void
    {
        ['repeatChange' => $repeat] = $this->scenarios(['repeatChange']);
        $unchanged = self::part($repeat, 'unchanged');
        $newDay = self::part($repeat, 'newDay');

        self::assertSame(1, $unchanged['calls']);
        self::assertSame(self::HINT_TEXT, $unchanged['text'], 'The line stays.');
        self::assertSame(2, $newDay['calls']);
        self::assertNull($newDay['text']);
    }

    public function testADayThePickerRefusesKeepsThePlayersDate(): void
    {
        ['refusedDay' => $refused] = $this->scenarios(['refusedDay']);

        self::assertSame('11.12.2026', $refused['date']);
        self::assertSame(0, $refused['submits']);
    }

    public function testAFailedOrOddAnswerShowsNothingAndLeavesTheFormAlone(): void
    {
        ['failures' => $failures, 'cleared' => $cleared] = $this->scenarios(['failures', 'cleared']);

        foreach (['offline', 'error', 'garbage', 'empty'] as $case) {
            $failure = self::part($failures, $case);

            self::assertNull($failure['text'], $case);
            self::assertSame([], $failure['buttons'], $case);
            self::assertSame('11.12.2026', $failure['date'], $case);
            self::assertSame(0, $failure['submits'], $case);
        }

        self::assertNull($cleared['text'], 'Taking the event away clears the line.');
        self::assertSame(1, $cleared['calls'], 'No event = nothing asked.');
    }

    /**
     * @param array<mixed> $scenario
     * @return array<mixed>
     */
    private static function part(array $scenario, string $key): array
    {
        $part = $scenario[$key] ?? null;
        self::assertIsArray($part, $key);

        return $part;
    }

    /**
     * @param list<string> $names
     * @return array<string, array<mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/event-day-hint-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($names), $answers);

        foreach ($answers as $index => $answer) {
            $crashed = $answer['crashed'] ?? null;
            self::assertNull($crashed, $names[$index] . ': ' . (is_string($crashed) ? $crashed : ''));
        }

        return array_combine($names, $answers);
    }
}
