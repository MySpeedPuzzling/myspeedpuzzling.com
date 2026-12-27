<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\FormType\LeagueWizardPlaceFormType;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The date picker (assets/datepicker_locale.js + datepicker_controller.js): an American organiser picked Monday and
 * Tuesday bar nights and both were saved a day late - the calendar started every week on Monday for every visitor,
 * so the column they read as Monday held Tuesday. The week now starts on the visitor's own first day, and the field
 * shows the weekday of what was picked. Runs the module and the real flatpickr (jsdom) under node, in several zones:
 * flatpickr works on the browser's wall time.
 */
final class DatePickerScriptTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function visitorZones(): iterable
    {
        yield 'Los Angeles' => ['America/Los_Angeles'];
        yield 'New York' => ['America/New_York'];
        yield 'UTC' => ['UTC'];
        yield 'Prague' => ['Europe/Prague'];
        yield 'Auckland' => ['Pacific/Auckland'];
    }

    public function testTheWeekStartsOnTheVisitorsFirstDay(): void
    {
        $cases = [
            // visitor, page, without week info (Firefox) => flatpickr's day (0 = Sunday)
            ['en-US', 'en', false, 0],
            ['en', 'en', false, 0],
            ['en-GB', 'en', false, 1],
            ['en-CA', 'en', false, 0],
            ['es-MX', 'es', false, 0],
            ['pt-BR', 'en', false, 0],
            ['ja-JP', 'ja', false, 0],
            ['ja', 'en', false, 0],
            ['de-DE', 'de', false, 1],
            ['fr-FR', 'fr', false, 1],
            ['cs-CZ', 'cs', false, 1],
            ['ar-EG', 'en', false, 6],
            ['dv-MV', 'en', false, 5],
            // The visitor's own choice inside the locale wins
            ['en-US-u-fw-mon', 'en', false, 1],
            // Czech pages keep Monday whoever comes
            ['en-US', 'cs', false, 1],
            // Firefox: the region, written or likely
            ['en-US', 'en', true, 0],
            ['en', 'en', true, 0],
            ['en-GB', 'en', true, 1],
            ['es', 'es', true, 1],
            ['es-MX', 'es', true, 0],
            ['ja', 'ja', true, 0],
            ['ar-EG', 'en', true, 6],
            ['de', 'de', true, 1],
            ['en-US', 'cs', true, 1],
            // No language at all reads as English (US), a broken one as Monday - what everybody had before
            ['', 'en', true, 0],
            ['not a locale!', 'en', false, 1],
        ];

        $results = $this->runInNode(['firstDays' => array_map(
            static fn (array $case): array => ['visitor' => $case[0], 'page' => $case[1], 'noWeekInfo' => $case[2]],
            $cases,
        )])['firstDays'];

        self::assertSame(array_column($cases, 3), $results);
    }

    /**
     * The table used without week info is CLDR's: for every region the engine knows, the same first day as the
     * engine's own week info. A failure lists the regions CLDR moved - update the table in datepicker_locale.js.
     */
    public function testTheRegionTableIsCldrs(): void
    {
        $results = $this->runInNode(['parity' => true, 'regions' => ['us', 'GB', 'IR', 'MV', '']]);

        self::assertSame([], $results['mismatches']);
        self::assertSame([0, 1, 6, 5, 1], $results['regions']);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function devicesTodays(): iterable
    {
        yield 'Los Angeles in the evening, no zone stored' => ['America/Los_Angeles', '2026-10-15T03:30:00Z', '15.10.2026', '14.10.2026'];
        yield 'Los Angeles, its zone stored' => ['America/Los_Angeles', '2026-10-15T03:30:00Z', '14.10.2026', '14.10.2026'];
        yield 'Auckland in the morning, no zone stored' => ['Pacific/Auckland', '2026-10-14T20:00:00Z', '14.10.2026', '15.10.2026'];
        yield 'at home in Auckland, now in Los Angeles' => ['America/Los_Angeles', '2026-10-15T03:30:00Z', '15.10.2026', '14.10.2026'];
        yield 'Los Angeles, the first night of winter time' => ['America/Los_Angeles', '2026-11-02T07:30:00Z', '02.11.2026', '01.11.2026'];
        yield 'Auckland, the first night of summer time' => ['Pacific/Auckland', '2026-09-27T11:30:00Z', '27.09.2026', '28.09.2026'];
        yield 'over the end of a year' => ['Pacific/Auckland', '2026-12-31T20:00:00Z', '31.12.2026', '01.01.2027'];
    }

    /**
     * docs/features/player-timezone.md "The day a new result starts with"
     */
    #[DataProvider('devicesTodays')]
    public function testAFreshResultStartsWithTheDevicesToday(string $zone, string $now, string $server, string $expected): void
    {
        [$day] = $this->startingDays([['now' => $now, 'server' => $server]], $zone);

        self::assertSame(['value' => $expected, 'mark' => $expected, 'latest' => null, 'changes' => $server === $expected ? [] : [$expected]], $day);
    }

    public function testTheServersDayStaysWhereTheDeviceHasNoSay(): void
    {
        $results = $this->startingDays([
            // Typed, or brought back by the browser: no longer the day the server put in
            ['now' => '2026-10-14T12:00:00Z', 'server' => '15.10.2026', 'value' => '03.10.2026'],
            ['now' => '2026-10-14T12:00:00Z', 'server' => '15.10.2026', 'value' => ''],
            // Not a fresh form (edit, refused, an official result): no mark
            ['now' => '2026-10-14T12:00:00Z', 'server' => null, 'value' => '15.10.2026'],
            // A clock years behind: the calendar has to allow the server's day; years ahead it does anyway
            ['now' => '2019-01-01T12:00:00Z', 'server' => '15.10.2026'],
            ['now' => '2031-01-01T12:00:00Z', 'server' => '15.10.2026'],
            // Two days: no zone explains it
            ['now' => '2026-10-13T12:00:00Z', 'server' => '15.10.2026'],
            // A fault
            ['now' => '', 'server' => '15.10.2026', 'broken' => true],
        ]);

        self::assertSame(['03.10.2026', '', '15.10.2026', '15.10.2026', '15.10.2026', '15.10.2026', '15.10.2026'], array_column($results, 'value'));
        self::assertSame([null, null, null, '15.10.2026', null, '15.10.2026', null], array_column($results, 'latest'));
        self::assertSame([], array_merge(...array_column($results, 'changes')));
    }

    /**
     * @param list<array<string, mixed>> $cases
     * @return list<array{value: string, mark: null|string, latest: null|string, changes: list<string>}>
     */
    private function startingDays(array $cases, string $zone = 'UTC'): array
    {
        /** @var list<array{value: string, mark: null|string, latest: null|string, changes: list<string>}> $days */
        $days = $this->runInNodeRaw(['startingDays' => $cases], $zone)['startingDays'];

        return $days;
    }

    /**
     * Before: a day the calendar does not allow left the field empty to the eye and still sent it.
     */
    #[DataProvider('visitorZones')]
    public function testTheStartingDayIsSeenAndSentByTheCalendarAndByTheDevicesOwnInput(string $zone): void
    {
        $cases = [];

        foreach ([false, true] as $touchFirst) {
            foreach ([-1, 0, 1, 40] as $offset) {
                $cases[] = ['offset' => $offset, 'touchFirst' => $touchFirst];
            }
        }

        /** @var list<array{native: bool, today: string, server: string, typed: string, fresh: array{sent: string, seen: string, chosen: int, marked: bool}, picked: array{sent: string, seen: string, chosen: int, marked: bool}, again: array{sent: string, seen: string, chosen: int, marked: bool}}> $results */
        $results = $this->runInNodeRaw(['startingDaysInField' => $cases], $zone)['startingDaysInField'];

        foreach ($cases as $i => $case) {
            $result = $results[$i];
            $name = sprintf('%s, %d days, %s', $zone, $case['offset'], $case['touchFirst'] ? 'touch' : 'mouse');

            self::assertSame($case['touchFirst'], $result['native'], $name);
            self::assertSame($case['offset'] === 40 ? $result['server'] : $result['today'], $result['fresh']['sent'], $name);
            self::assertSame(1, $result['fresh']['chosen'], $name);
            self::assertNotSame('', $result['fresh']['seen'], $name);
            self::assertTrue($result['fresh']['marked'], $name);

            foreach (['picked', 'again'] as $state) {
                self::assertSame($result['typed'], $result[$state]['sent'], $name . ', ' . $state);
                self::assertFalse($result[$state]['marked'], $name . ', ' . $state);
            }
        }
    }

    #[DataProvider('visitorZones')]
    public function testThePickedDayIsShownWithItsWeekdayInThePageLanguage(string $zone): void
    {
        $shown = $this->runInNode(['shown' => [
            ['day' => '2026-10-05', 'lang' => 'en'],
            ['day' => '2026-10-05', 'time' => '18:45', 'lang' => 'en'],
            ['day' => '2026-10-05', 'time' => '09:05', 'lang' => 'en'],
            ['day' => '2026-10-05', 'lang' => 'cs'],
            ['day' => '2026-10-05', 'lang' => 'de'],
            ['day' => '2026-10-05', 'lang' => 'es'],
            ['day' => '2026-10-05', 'lang' => 'fr'],
            ['day' => '2026-10-05', 'time' => '18:45', 'lang' => 'ja'],
            // Around a DST change and the year's end
            ['day' => '2026-03-29', 'time' => '23:30', 'lang' => 'en'],
            ['day' => '2026-12-31', 'lang' => 'en'],
        ]], $zone)['shown'];

        // ICU versions differ on the commas, never on the day
        $expected = [
            '/^Mon,? 5 Oct 2026$/',
            '/^Mon,? 5 Oct 2026,? 18:45$/',
            '/^Mon,? 5 Oct 2026,? 09:05$/',
            '/^po,? 5\. 10\. 2026$/u',
            '/^Mo\.,? 5\. Okt\. 2026$/',
            '/^lun,? 5 oct 2026$/',
            '/^lun\.,? 5 oct\. 2026$/',
            '/^2026年10月5日\(月\),? 18:45$/u',
            '/^Sun,? 29 Mar 2026,? 23:30$/',
            '/^Thu,? 31 Dec 2026$/',
        ];

        self::assertCount(count($expected), $shown);

        foreach ($expected as $i => $pattern) {
            self::assertMatchesRegularExpression($pattern, $shown[$i], sprintf('%s, case %d', $zone, $i));
        }
    }

    /**
     * The real flatpickr with the controller's options, for the fields as the pages render them (value = what the
     * server put in: an edit form or a 422 re-render) - the submitted value stays the form's own format.
     */
    #[DataProvider('visitorZones')]
    public function testTheRealPickerReadsShowsAndSubmitsTheSameDay(string $zone): void
    {
        [$american, $british, $czechPage, $dateTime, $timeOnly, $comparison, $profileFilter] = $this->runInNode(['pickers' => [
            // Event dates, the add-time form: an American visitor on an English page picks the next day
            ['lang' => 'en', 'visitor' => 'en-US', 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y'], 'value' => '05.10.2026', 'click' => 'October 6, 2026'],
            ['lang' => 'en', 'visitor' => 'en-GB', 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y', 'maxDate' => 'today'], 'value' => '05.10.2026'],
            ['lang' => 'cs', 'visitor' => 'en-US', 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y'], 'value' => '05.10.2026'],
            // Round start, registration window
            ['lang' => 'en', 'visitor' => 'en-US', 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y H:i', 'enableTime' => true, 'time_24hr' => true], 'value' => '05.10.2026 18:45'],
            // A round's start time on a day the form already knows
            ['lang' => 'en', 'visitor' => 'en-US', 'options' => ['noCalendar' => true, 'enableTime' => true, 'time_24hr' => true, 'dateFormat' => 'H:i'], 'value' => '18:45'],
            // The comparison's custom range: its own shown-input classes, inside the modal
            ['lang' => 'de', 'visitor' => 'de-DE', 'options' => ['dateFormat' => 'Y-m-d', 'altInput' => true, 'altInputClass' => 'form-control form-control-sm', 'maxDate' => 'today', 'static' => true], 'value' => '2026-10-05', 'refused' => true],
            // The profile's results filter (Live model on the input itself): no second input, shown as typed
            ['lang' => 'en', 'visitor' => 'en-US', 'options' => ['dateFormat' => 'd.m.Y', 'maxDate' => 'today'], 'value' => '05.10.2026'],
        ]], $zone)['pickers'];

        // Sunday first for the American: Monday 5 October sits under "Mon", in the second column...
        self::assertSame(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], $american['weekdays']);
        self::assertSame(1, $american['columns']['October 5, 2026']);
        self::assertSame('05.10.2026', $american['value']);
        self::assertMatchesRegularExpression('/^Mon,? 5 Oct 2026$/', (string) $american['shown']);
        // ... and a click on the next day submits that day and shows its weekday
        self::assertSame('06.10.2026', $american['clickedValue'] ?? null);
        // The visible input carries the field's label and description (the <label for> points at the hidden original)
        self::assertSame('Starting', $american['shownName']);
        self::assertSame('field_help', $american['shownDescribedBy']);
        // ... and "Go there" of a refused form leads to it
        self::assertTrue($american['goesToShown']);
        self::assertTrue($timeOnly['goesToShown']);
        self::assertMatchesRegularExpression('/^Tue,? 6 Oct 2026$/', (string) ($american['clickedShown'] ?? ''));

        // Monday first for the British visitor (the grid everybody had before): there the second column - Monday for
        // an American - held Tuesday 6 October
        self::assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], $british['weekdays']);
        self::assertSame(0, $british['columns']['October 5, 2026']);
        self::assertSame(1, $british['columns']['October 6, 2026']);
        self::assertSame('05.10.2026', $british['value']);
        self::assertMatchesRegularExpression('/^Mon,? 5 Oct 2026$/', (string) $british['shown']);

        // Czech pages: Monday first and Czech names, whoever comes
        self::assertSame(['Po', 'Út', 'St', 'Čt', 'Pá', 'So', 'Ne'], $czechPage['weekdays']);
        self::assertSame('05.10.2026', $czechPage['value']);
        self::assertMatchesRegularExpression('/^po,? 5\. 10\. 2026$/u', (string) $czechPage['shown']);

        self::assertSame('05.10.2026 18:45', $dateTime['value']);
        self::assertMatchesRegularExpression('/^Mon,? 5 Oct 2026,? 18:45$/', (string) $dateTime['shown']);

        self::assertSame('18:45', $timeOnly['value']);
        self::assertNull($timeOnly['shown']);
        self::assertNull($timeOnly['shownName'], 'no second input, nothing to label');

        self::assertSame('2026-10-05', $comparison['value']);
        self::assertMatchesRegularExpression('/^Mo\.,? 5\. Okt\. 2026$/', (string) $comparison['shown']);
        // It came back wrong: the red edge is on the input that is seen, whatever class that one was given
        self::assertSame('form-control form-control-sm is-invalid', $comparison['shownClass']);
        self::assertSame('true', $comparison['shownInvalid']);
        self::assertNull($american['shownInvalid']);
        self::assertSame(['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'], $comparison['weekdays']);

        self::assertSame('05.10.2026', $profileFilter['value']);
        self::assertNull($profileFilter['shown']);
        self::assertSame('Sun', $profileFilter['weekdays'][0]);
    }

    /**
     * Jan 2026-12-12: native where people tap, our calendar where they click. On a touch-first phone the field becomes
     * the device's own picker (flatpickr's mobile mode) and still submits the form's own format, so no server reads a
     * different value; scripts that set the day (the event-day hint, the round dates) keep working through setDate.
     */
    #[DataProvider('visitorZones')]
    public function testAPhoneGetsTheDevicesOwnPickerAndTheFormItsOwnFormat(string $zone): void
    {
        [$addForm, $dateTime, $timeOnly, $isoRange, $seconds, $desktopTouch, $phoneMouse, $multiple, $noLabel] = $this->runDevices([
            // The add-time form's day: d.m.Y, not after today, the event-day hint sets a day by script
            ['userAgent' => 'phone', 'touchFirst' => true, 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y', 'maxDate' => '31.12.2026'], 'value' => '05.10.2026', 'nativeValue' => '2026-10-06', 'setDate' => ['07.10.2026', 'd.m.Y']],
            // A round's start (d.m.Y H:i) with a min
            ['userAgent' => 'phone', 'touchFirst' => true, 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y H:i', 'enableTime' => true, 'time_24hr' => true, 'minDate' => '01.10.2026 08:00', 'maxDate' => '31.10.2026 00:00'], 'value' => '05.10.2026 18:45', 'nativeValue' => '2026-10-06T09:30'],
            // A round's start time only
            ['userAgent' => 'phone', 'touchFirst' => true, 'options' => ['noCalendar' => true, 'enableTime' => true, 'time_24hr' => true, 'dateFormat' => 'H:i'], 'value' => '18:45', 'nativeValue' => '07:15'],
            // Statistics / Insights / records ranges: Y-m-d both ways
            ['userAgent' => 'phone', 'touchFirst' => true, 'options' => ['altInput' => true, 'dateFormat' => 'Y-m-d', 'maxDate' => '2026-12-31', 'static' => true], 'value' => '', 'nativeValue' => '2026-03-01'],
            // The organisers' scheduled start with seconds
            ['userAgent' => 'phone', 'touchFirst' => true, 'options' => ['altInput' => true, 'dateFormat' => 'Y-m-d\\TH:i:S', 'enableTime' => true, 'enableSeconds' => true, 'time_24hr' => true, 'minDate' => '2026-10-05T18:00:00'], 'value' => '2026-10-05T18:45:30', 'nativeValue' => '2026-10-05T19:00:05'],
            // A desktop browser that says touch (a touch laptop's odd answer): flatpickr's own check keeps the calendar
            ['userAgent' => 'desktop', 'touchFirst' => true, 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y'], 'value' => '05.10.2026'],
            // A phone with a mouse (not touch-first): the calendar
            ['userAgent' => 'phone', 'touchFirst' => false, 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y'], 'value' => '05.10.2026'],
            // Many days at once (the series' dates): no native picker can, the calendar stays
            ['userAgent' => 'phone', 'touchFirst' => true, 'options' => ['mode' => 'multiple', 'dateFormat' => 'd.m.Y'], 'value' => '05.10.2026'],
            // A field without a <label for>: nothing to retarget
            ['userAgent' => 'phone', 'touchFirst' => true, 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y'], 'value' => '05.10.2026', 'label' => false],
        ], $zone);
        [$optionalDesktop, $optionalInGroup, $optionalPhone, $iconInGroup, $timeWithIcon, $iconInPlainBox] = $this->runDevices([
            // An optional range bound on a desktop: × empties it (flatpickr's inputs are read-only)
            ['userAgent' => 'desktop', 'touchFirst' => false, 'options' => ['altInput' => true, 'dateFormat' => 'Y-m-d'], 'value' => '2026-03-01', 'required' => false],
            // The profile's filter: no second input, inside an input group
            ['userAgent' => 'desktop', 'touchFirst' => false, 'options' => ['dateFormat' => 'd.m.Y'], 'value' => '', 'required' => false, 'group' => true, 'setDate' => ['05.10.2026', 'd.m.Y']],
            // A phone: the device's picker has its own Clear
            ['userAgent' => 'phone', 'touchFirst' => true, 'options' => ['altInput' => true, 'dateFormat' => 'Y-m-d'], 'value' => '2026-03-01', 'required' => false],
            // An event's date, a round's start time, "Don't show this result yet": the field draws its own icon at the end
            ['userAgent' => 'desktop', 'touchFirst' => false, 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y'], 'value' => '18.01.2027', 'required' => false, 'group' => true, 'icon' => true],
            ['userAgent' => 'desktop', 'touchFirst' => false, 'options' => ['noCalendar' => true, 'enableTime' => true, 'time_24hr' => true, 'dateFormat' => 'H:i'], 'value' => '18:45', 'required' => false, 'group' => true, 'icon' => true],
            ['userAgent' => 'desktop', 'touchFirst' => false, 'options' => ['altInput' => true, 'dateFormat' => 'd.m.Y'], 'value' => '18.01.2027', 'required' => false, 'group' => 'position-relative', 'icon' => true],
        ], $zone);

        self::assertTrue($optionalDesktop['hasClear']);
        self::assertTrue($optionalDesktop['clearShownAtStart'] ?? null);
        self::assertTrue($optionalDesktop['clearInBox'] ?? null);
        self::assertSame('', $optionalDesktop['afterClear'] ?? null);
        self::assertFalse($optionalDesktop['clearShownAfterClear'] ?? null);
        self::assertContains('change', $optionalDesktop['fired']);
        self::assertSame(0, $optionalDesktop['leftAfterDestroy']);

        self::assertTrue($optionalInGroup['hasClear']);
        self::assertTrue($optionalInGroup['clearShownAtStart'] ?? null, 'shown once a day was set');
        self::assertFalse($optionalInGroup['clearInBox'] ?? null);
        self::assertStringContainsString('btn', (string) ($optionalInGroup['clearClasses'] ?? ''));
        self::assertSame('', $optionalInGroup['afterClear'] ?? null);
        self::assertStringNotContainsString('before-icon', (string) ($optionalInGroup['clearClasses'] ?? ''));

        // The × stands before the field's own icon, never over it (reported 2026-12-13)
        foreach ([$iconInGroup, $timeWithIcon, $iconInPlainBox] as $withIcon) {
            self::assertSame('date-picker-clear date-picker-clear--before-icon', $withIcon['clearClasses'] ?? null);
            self::assertFalse($withIcon['clearInBox'] ?? null);
            self::assertTrue($withIcon['clearAfterShown'] ?? null, 'the style that keeps the text clear of the × needs it right after the shown input');
            self::assertSame('', $withIcon['afterClear'] ?? null);
            self::assertFalse($withIcon['clearShownAfterClear'] ?? null);
            self::assertSame(0, $withIcon['leftAfterDestroy']);
        }

        self::assertFalse($optionalPhone['hasClear']);
        // A required field gets none
        self::assertFalse($addForm['hasClear']);
        self::assertFalse($desktopTouch['hasClear']);

        self::assertTrue($addForm['native']);
        self::assertSame('date', $addForm['nativeType']);
        self::assertSame('2026-10-05', $addForm['nativeValue']);
        self::assertSame('2026-12-31', $addForm['nativeMax']);
        self::assertTrue($addForm['nativeRequired']);
        self::assertNull($addForm['nativeTabindex'], 'the normal tab order, not flatpickr\'s tabindex 1');
        self::assertTrue($addForm['nativeIsField'], 'the controller must skip it: it carries the field\'s classes');
        self::assertSame('hidden', $addForm['fieldType']);
        self::assertSame('05.10.2026', $addForm['value'], 'the form keeps its own format');
        // The label now opens the device's picker
        self::assertSame('field-native', $addForm['nativeId']);
        self::assertSame('field-native', $addForm['labelFor']);
        self::assertSame('#field-native', $addForm['goesTo']);
        // The player picks a day: the form gets it in d.m.Y and hears change + input (Live, the add form's checks)
        self::assertSame('06.10.2026', $addForm['afterNative'] ?? null);
        // A script sets a day (event-day hint): the field and the device's input follow, change is fired
        self::assertSame('07.10.2026', $addForm['afterSetDate'] ?? null);
        self::assertSame('2026-10-07', $addForm['nativeAfterSetDate'] ?? null);
        self::assertContains('change', $addForm['fired']);
        self::assertContains('input', $addForm['fired']);

        self::assertSame('datetime-local', $dateTime['nativeType']);
        self::assertSame('2026-10-05T18:45', $dateTime['nativeValue'], 'the browser drops :00 seconds');
        self::assertSame('2026-10-01T08:00', $dateTime['nativeMin'], 'a date-time min carries its time');
        self::assertSame('2026-10-31T23:59', $dateTime['nativeMax'], 'a date-time max = the end of its day');
        self::assertSame('06.10.2026 09:30', $dateTime['afterNative'] ?? null);

        self::assertSame('time', $timeOnly['nativeType']);
        self::assertSame('07:15', $timeOnly['afterNative'] ?? null);

        self::assertSame('date', $isoRange['nativeType']);
        self::assertSame('', $isoRange['nativeValue']);
        self::assertSame('2026-03-01', $isoRange['afterNative'] ?? null);

        self::assertSame('datetime-local', $seconds['nativeType']);
        // (jsdom writes ".000" after the seconds, a browser does not)
        self::assertMatchesRegularExpression('/^2026-10-05T18:45:30(\.000)?$/', (string) $seconds['nativeValue']);
        self::assertSame('2026-10-05T19:00:05', $seconds['afterNative'] ?? null);

        self::assertFalse($desktopTouch['native']);
        self::assertSame('05.10.2026', $desktopTouch['value']);
        self::assertSame('field', $desktopTouch['labelFor']);
        self::assertFalse($phoneMouse['native']);
        self::assertFalse($multiple['native']);

        self::assertTrue($noLabel['native']);
        self::assertNull($noLabel['labelFor']);
        self::assertSame('05.10.2026', $noLabel['afterSetDate'] ?? $noLabel['value']);
    }

    /**
     * The form of a window ("Edit time" from the profile): its calendar lies on <body>, over the window. Escape closes the
     * calendar and only the next one the window with everything typed in it; the calendar goes along when the window
     * scrolls; a window closed with its calendar open leaves nothing behind.
     */
    public function testACalendarOverAWindow(): void
    {
        $result = $this->runInNodeRaw(['overWindow' => true])['overWindow'];

        self::assertSame([
            'opened' => true,
            'placedOnScroll' => 1,
            'openAfterEscape' => false,
            'windowHeardFirst' => 0,
            'placedWhenClosed' => 0,
            'windowHeardSecond' => 1,
            'calendarsLeft' => 0,
            'windowHeardThird' => 2,
        ], $result);
    }

    /**
     * A time field people may type in (the league wizard's start time): the script reads the same cases as the server
     * (TypedClockTimeTest), and the real picker writes the time back as it is stored
     */
    public function testATypedTimeIsReadAndWrittenBack(): void
    {
        /** @var list<array{typed: string, time: null|string}> $cases */
        $cases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/typed-clock-time-cases.json'), true, flags: JSON_THROW_ON_ERROR);
        $options = json_decode(LeagueWizardPlaceFormType::START_TIME_OPTIONS, true);
        $results = $this->runInNodeRaw([
            'clockTimes' => array_column($cases, 'typed'),
            'typedInPicker' => [
                ['options' => $options, 'typed' => ['1800', '6:30 pm', '19:15']],
                // The page shown again with a time that is the example as well: it is an answer, not the example
                ['options' => $options, 'given' => '18:30', 'placeholder' => '18:30', 'typed' => [null]],
                // What it cannot read is kept and marked (never wiped); read again, or emptied, the mark goes
                ['options' => $options, 'given' => '18:00', 'marks' => true, 'unreadable' => 'Type it like 18:00', 'typed' => ['half past six', '6:30p', 'noon?', '', '7 pm']],
                // A bare hour read as a morning is said next to the field, the value kept; "07:00", "7 am", "noon" and a
                // 24-hour evening are meant as typed
                ['options' => $options, 'marks' => true, 'morning' => '%time% in the morning? For the evening type %evening%.', 'typed' => ['7', '6.30', '07:00', '7 am', '19:00', '11:15', 'Noon ']],
            ],
        ]);

        self::assertSame(array_column($cases, 'time'), $results['clockTimes'] ?? null);
        self::assertSame([
            ['18:00', '18:30', '19:15'],
            ['18:30'],
            ['half past six ! (Type it like 18:00)', '18:30', 'noon? ! (Type it like 18:00)', '', '19:00'],
            ['07:00 = 07:00 in the morning? For the evening type 19:00.', '06:30 = 06:30 in the morning? For the evening type 18:30.', '07:00', '07:00', '19:00', '11:15 = 11:15 in the morning? For the evening type 23:15.', '12:00'],
        ], $results['typedInPicker'] ?? null);
    }

    public function testTouchFirstMeansNoHoverAndACoarsePointer(): void
    {
        self::assertSame([true, false, false], $this->runInNodeRaw(['touchFirst' => [
            ['touch' => true],
            ['touch' => false],
            ['touch' => true, 'broken' => true],
        ]])['touchFirst'] ?? null);
    }

    /**
     * @param list<array<string, mixed>> $devices
     * @return list<array{hasClear: bool, leftAfterDestroy: int, clearShownAtStart?: bool, clearInBox?: bool, clearClasses?: string, clearAfterShown?: bool, afterClear?: string, clearShownAfterClear?: bool, native: bool, nativeType: null|string, nativeValue: null|string, nativeMin: null|string, nativeMax: null|string, nativeRequired: null|bool, nativeTabindex: null|string, nativeIsField: null|bool, labelFor: null|string, nativeId: null|string, goesTo: null|string, fieldType: string, value: string, fired: list<string>, afterNative?: string, afterSetDate?: string, nativeAfterSetDate?: null|string}>
     */
    private function runDevices(array $devices, string $zone): array
    {
        /** @var list<array{hasClear: bool, leftAfterDestroy: int, clearShownAtStart?: bool, clearInBox?: bool, clearClasses?: string, clearAfterShown?: bool, afterClear?: string, clearShownAfterClear?: bool, native: bool, nativeType: null|string, nativeValue: null|string, nativeMin: null|string, nativeMax: null|string, nativeRequired: null|bool, nativeTabindex: null|string, nativeIsField: null|bool, labelFor: null|string, nativeId: null|string, goesTo: null|string, fieldType: string, value: string, fired: list<string>, afterNative?: string, afterSetDate?: string, nativeAfterSetDate?: null|string}> $results */
        $results = $this->runInNodeRaw(['devices' => $devices], $zone)['devices'] ?? [];

        return $results;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function runInNodeRaw(array $input, string $zone = 'UTC'): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/datepicker-harness.mjs'], env: ['TZ' => $zone]);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, mixed> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $results;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     firstDays: list<int>,
     *     regions: list<int>,
     *     mismatches: list<string>,
     *     shown: list<string>,
     *     pickers: list<array{weekdays: list<string>, value: string, shown: null|string, shownClass: null|string, shownName: null|string, shownInvalid: null|string, shownDescribedBy: null|string, goesToShown: bool, columns: array<string, int>, clickedValue?: string, clickedShown?: null|string}>,
     * }
     */
    private function runInNode(array $input, string $zone = 'UTC'): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/datepicker-harness.mjs'], env: ['TZ' => $zone]);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array{firstDays: list<int>, regions: list<int>, mismatches: list<string>, shown: list<string>, pickers: list<array{weekdays: list<string>, value: string, shown: null|string, shownClass: null|string, shownName: null|string, shownInvalid: null|string, shownDescribedBy: null|string, goesToShown: bool, columns: array<string, int>, clickedValue?: string, clickedShown?: null|string}>} $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $results;
    }
}
