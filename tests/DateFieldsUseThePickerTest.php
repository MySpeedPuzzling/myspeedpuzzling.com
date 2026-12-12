<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Jan 2026-12-12: one date picker everywhere - our calendar with a mouse, the device's own picker on a phone
 * (datepicker_controller.js + flatpickr's mobile mode). A field typed `date` / `datetime-local` / `time` by hand or by a
 * Symfony form with html5 on would show the browser's own field on a desktop too: give it the `date-picker` class and
 * `data-datepicker-options` instead (the posted format stays what the server reads - `dateFormat`).
 */
final class DateFieldsUseThePickerTest extends TestCase
{
    private const string NATIVE_TYPES = '(date|datetime-local|time|month|week)';

    public function testNoTemplateRendersTheBrowsersOwnDateField(): void
    {
        $offenders = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig') as $file) {
            // Comments describe, they render nothing
            $content = (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents());

            // `<input type="date">` (not data-type=…) and a form widget given the type in Twig (`type: 'date'`)
            foreach (
                [
                '/<input\b[^>]*(?<![\w-])type\s*=\s*["\']' . self::NATIVE_TYPES . '["\']/i',
                '/[{,]\s*["\']?type["\']?\s*:\s*["\']' . self::NATIVE_TYPES . '["\']/i',
                ] as $pattern
            ) {
                if (preg_match($pattern, $content, $match) === 1) {
                    $offenders[] = $file->getRelativePathname() . ': ' . $match[0];
                }
            }
        }

        self::assertSame([], $offenders, 'Use a text input with class "date-picker" and data-datepicker-options (DateFieldsUseThePickerTest)');
    }

    public function testEveryFormDateFieldLeavesTheBrowsersOwnFieldOff(): void
    {
        $offenders = [];
        $fields = 0;

        foreach (new Finder()->files()->in(__DIR__ . '/../src')->name('*.php') as $file) {
            $content = $file->getContents();

            // A field added without options keeps html5 on
            if (preg_match('/\b(DateType|DateTimeType|TimeType|BirthdayType)::class\s*\)/', $content, $bare) === 1) {
                $offenders[] = $file->getRelativePathname() . ': ' . $bare[0] . ' without options';
            }

            if (preg_match_all('/->add\([^;]*?\b(DateType|DateTimeType|TimeType|BirthdayType)::class,\s*\[(.*?)\]\);/s', $content, $matches, PREG_SET_ORDER) === 0) {
                continue;
            }

            foreach ($matches as $match) {
                $fields++;

                if (preg_match("/'html5'\\s*=>\\s*false/", $match[2]) !== 1) {
                    $offenders[] = $file->getRelativePathname() . ': ' . strtok(trim($match[0]), "\n");
                }
            }
        }

        self::assertGreaterThan(5, $fields, 'the scan finds the forms\' date fields');
        self::assertSame([], $offenders, "Set 'html5' => false and let the date picker take the field over (DateFieldsUseThePickerTest)");
    }
}
