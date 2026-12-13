<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The hint under a round's start time (assets/controllers/start_time_hint_controller.js, real Stimulus, real flatpickr)
 * in jsdom (tests/start-time-hint-harness.mjs): a start between 0:00 and 6:59 shows the "24-hour format?" alert and
 * 7:00 or later hides it - typed in our picker on a desktop and in the phone's own time / date-time input alike; a zone
 * chosen on the page renames the zone; an alert the server rendered is left as it is (no blip); the phone's wording
 * (CSS shows it on a touch-first device) is filled with the desktop's. One node process for the whole class (~2 s of
 * node; flatpickr + Stimulus load once). The server's side: NightStartTimeTest (same cases), StartTimeZoneLabelTest and the page tests
 * (EventWizardTest, EventWizardSeveralRoundsTest, EventWizardSeriesTest, CompetitionRoundTimezoneTest).
 */
final class StartTimeHintScriptTest extends TestCase
{
    private const array SCENARIOS = ['cases', 'desktopTime', 'phoneTime', 'dateTimeFields', 'serverRendered', 'zoneSelect', 'basicsCountry', 'disconnected'];

    /** @var null|array<string, array<string, mixed>> */
    private static null|array $results = null;

    public function testTheBrowserReadsTheStartLikeTheServer(): void
    {
        /** @var list<array{value: string, night: null|array{time: string, hour12: string, afternoon: string}}> $cases */
        $cases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/start-time-hint-cases.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($cases, self::scenario('cases')['results']);
    }

    public function testOurPickerOnADesktopAsksAboutANightStartOnly(): void
    {
        $result = self::scenario('desktopTime');

        self::assertFalse($result['mobile']);
        self::assertSame(['shown' => false, 'text' => null, 'zone' => 'Eastern Time (Toronto)'], $result['start'], 'Nothing changes before the organiser does anything.');
        self::assertSame([
            'shown' => true,
            'text' => 'Starting at 2:00 in the early hours? Times are in 24-hour format and in Eastern Time (Toronto). For 2 PM, enter 14:00.',
            'zone' => 'Eastern Time (Toronto)',
            'value' => '02:00',
        ], $result['night']);
        self::assertFalse(self::part($result, 'afternoon')['shown']);
        self::assertSame('Starting at 6:59 in the early hours? Times are in 24-hour format and in Eastern Time (Toronto). For 6:59 PM, enter 18:59.', self::part($result, 'lastNight')['text']);
        self::assertFalse(self::part($result, 'morning')['shown'], '7:00 is no longer the night.');
    }

    public function testThePhonesOwnInputAsksToo(): void
    {
        $result = self::scenario('phoneTime');

        self::assertTrue($result['mobile']);
        self::assertSame('time', $result['nativeType']);
        self::assertSame('00:30', self::part($result, 'night')['value']);
        self::assertSame('Starting at 0:30 in the early hours? Times are in 24-hour format and in Eastern Time (Toronto). For 12:30 PM, enter 12:30.', self::part($result, 'night')['text']);
        // The phone's wording (shown there by CSS) is filled too
        self::assertSame('Starting at 12:30 AM, in the early hours? Times are in Eastern Time (Toronto). For an afternoon start, choose 12:30 PM.', self::part($result, 'night')['touch']);
        self::assertFalse(self::part($result, 'evening')['shown']);
    }

    public function testDayAndTimeFieldsReadTheirTime(): void
    {
        $result = self::scenario('dateTimeFields');

        self::assertTrue(self::part($result, 'desktop')['altInput']);
        self::assertSame('Starting at 1:15 in the early hours? Times are in 24-hour format and in Eastern Time (Toronto). For 1:15 PM, enter 13:15.', self::part($result, 'desktop')['text']);
        self::assertFalse(self::part($result, 'desktopDay')['shown'], 'The day\'s digits never count as the time.');
        self::assertSame('datetime-local', $result['nativeType']);
        self::assertSame('2027-06-15T04:00', self::part($result, 'phone')['value']);
        self::assertSame('Starting at 4:00 in the early hours? Times are in 24-hour format and in Eastern Time (Toronto). For 4 PM, enter 16:00.', self::part($result, 'phone')['text']);
    }

    public function testAnAlertTheServerRenderedIsLeftAsItIs(): void
    {
        $result = self::scenario('serverRendered');

        self::assertSame(0, $result['mutations'], 'Connecting changes nothing on the page - no blip on load, Back or a morph.');
        self::assertSame(['shown' => true, 'text' => $result['serverText'], 'zone' => 'Eastern Time (Toronto)'], $result['afterReconnect']);
    }

    public function testTheZoneQuestionRenamesTheZone(): void
    {
        $result = self::scenario('zoneSelect');

        self::assertSame('Eastern Time (Toronto)', self::part($result, 'before')['zone']);
        self::assertSame('Central Time (Chicago)', self::part($result, 'after')['zone']);
        self::assertSame('Starting at 3:00 in the early hours? Times are in 24-hour format and in Central Time (Chicago). For 3 PM, enter 15:00.', self::part($result, 'after')['text']);
        self::assertFalse(self::part($result, 'hidden')['shown']);
    }

    public function testBasicsFollowsTheCountryWhileTheZoneQuestionIsHidden(): void
    {
        $result = self::scenario('basicsCountry');

        self::assertSame('Central European Time (Berlin)', $result['germany']);
        self::assertSame('Central European Time', $result['none'], 'No country: the fallback zone, without a city the event is not known to be in.');
        self::assertIsString($result['question']);
        self::assertStringStartsWith('Pacific Time', $result['question'], 'The shown zone question wins over the country.');
    }

    public function testAControllerGoneFromThePageListensNoMore(): void
    {
        self::assertSame('Eastern Time (Toronto)', self::scenario('disconnected')['zone']);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function part(array $result, string $key): array
    {
        $part = $result[$key] ?? null;
        self::assertIsArray($part);

        /** @var array<string, mixed> $part */
        return $part;
    }

    /**
     * @return array<string, mixed>
     */
    private static function scenario(string $name): array
    {
        if (self::$results === null) {
            $node = new ExecutableFinder()->find('node');
            self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

            $process = new Process([$node, __DIR__ . '/start-time-hint-harness.mjs']);
            $process->setInput((string) json_encode(self::SCENARIOS, JSON_THROW_ON_ERROR));
            $process->setTimeout(60);
            $process->mustRun();

            /** @var list<array<string, mixed>> $answers */
            $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertCount(count(self::SCENARIOS), $answers);
            self::$results = array_combine(self::SCENARIOS, $answers);
        }

        $result = self::$results[$name];
        $crashed = $result['crashed'] ?? null;
        self::assertNull($crashed, $name . ': ' . (is_string($crashed) ? $crashed : ''));

        return $result;
    }
}
