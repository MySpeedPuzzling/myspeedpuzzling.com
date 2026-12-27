<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\DatePrecision;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\DateLocale;
use SpeedPuzzling\Web\Services\ResultDateFormatter;
use SpeedPuzzling\Web\Value\DatePrecision;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * THE date of a result (docs/features/data-import/date-precision.md "Showing"): a day, a month or a year, in every
 * language - and a day written exactly as the templates wrote it before precision existed.
 */
final class ResultDateFormatterTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string, string, string, string, string}>
     */
    public static function locales(): iterable
    {
        //                  day, numeric    day, medium        month, numeric  month, medium     year
        yield 'en' => ['en', '15 Mar 2021', '15 Mar 2021', 'Mar 2021', 'March 2021', '2021'];
        yield 'cs' => ['cs', '15.03.2021', '15. 3. 2021', 'březen 2021', 'březen 2021', '2021'];
        yield 'de' => ['de', '15.03.2021', '15.03.2021', 'März 2021', 'März 2021', '2021'];
        yield 'es' => ['es', '15.03.2021', '15 mar 2021', 'mar 2021', 'marzo de 2021', '2021'];
        yield 'fr' => ['fr', '15.03.2021', '15 mars 2021', 'mars 2021', 'mars 2021', '2021'];
        yield 'ja' => ['ja', '15.03.2021', '2021/03/15', '2021年3月', '2021年3月', '2021年'];
    }

    #[DataProvider('locales')]
    public function testADayAMonthAndAYearInEveryLanguage(string $locale, string $dayNumeric, string $dayMedium, string $monthNumeric, string $monthMedium, string $year): void
    {
        self::bootKernel();
        $formatter = self::getContainer()->get(ResultDateFormatter::class);
        // As stored: a day at midnight; a month and a year on their first day
        $day = new DateTimeImmutable('2021-03-15 00:00:00', new DateTimeZone('UTC'));
        $month = new DateTimeImmutable('2021-03-01 00:00:00', new DateTimeZone('UTC'));
        $january = new DateTimeImmutable('2021-01-01 00:00:00', new DateTimeZone('UTC'));

        $nbsp = static fn (string $text): string => str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);

        self::assertSame($dayNumeric, $formatter->format($day, DatePrecision::Day, ResultDateFormatter::STYLE_NUMERIC, $locale));
        self::assertSame($dayMedium, $nbsp($formatter->format($day, null, ResultDateFormatter::STYLE_MEDIUM, $locale)));
        self::assertSame($monthNumeric, $nbsp($formatter->format($month, DatePrecision::Month, ResultDateFormatter::STYLE_NUMERIC, $locale)));
        self::assertSame($monthMedium, $nbsp($formatter->format($month, 'month', ResultDateFormatter::STYLE_MEDIUM, $locale)));
        self::assertSame($year, $formatter->format($january, DatePrecision::Year, ResultDateFormatter::STYLE_NUMERIC, $locale));
        self::assertSame($year, $formatter->format($january, 'year', ResultDateFormatter::STYLE_MEDIUM, $locale));

        // Never the first day a period is stored on
        self::assertStringNotContainsString('01', $formatter->format($month, DatePrecision::Month, ResultDateFormatter::STYLE_NUMERIC, $locale));
        self::assertSame('2021-03', ResultDateFormatter::machine($month, DatePrecision::Month));
        self::assertSame('2021', ResultDateFormatter::machine($january, DatePrecision::Year));
        self::assertSame('2021-03-15', ResultDateFormatter::machine($day));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function newYear(): iterable
    {
        yield 'en' => ['en', '31 Dec', '31 Dec 2026'];
        yield 'cs' => ['cs', '31. 12.', '31. 12. 2026'];
        yield 'de' => ['de', '31. Dez.', '31. Dez. 2026'];
        yield 'es' => ['es', '31 dic', '31 dic 2026'];
        yield 'fr' => ['fr', '31 déc.', '31 déc. 2026'];
        yield 'ja' => ['ja', '12月31日', '2026年12月31日'];
    }

    /**
     * Lists leave the year out while it is this one: a result of 31 December gets its year back at midnight in Prague, and
     * one of 1 January loses it then.
     */
    #[DataProvider('newYear')]
    public function testTheYearComesBackAtNewYear(string $locale, string $thisYear, string $lastYear): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $clock = new MockClock('2026-12-31 22:59:59 UTC');
        $formatter = new ResultDateFormatter($container->get(TranslatorInterface::class), $clock, $container->get(DateLocale::class));
        $result = new DateTimeImmutable('2026-12-31 20:00:00', new DateTimeZone('UTC'));
        $shown = static fn (DateTimeImmutable $day): string => str_replace(["\u{00A0}", "\u{202F}"], ' ', $formatter->format($day, DatePrecision::Day, ResultDateFormatter::STYLE_COMPACT, $locale));

        self::assertSame($thisYear, $shown($result));
        self::assertStringContainsString('2027', $shown($result->modify('+1 day')));

        $clock->modify('+1 second');

        self::assertSame($lastYear, $shown($result));
        self::assertStringNotContainsString('2027', $shown($result->modify('+1 day')));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function digits(): iterable
    {
        yield 'en' => ['en', '3 Oct', '3 Oct 2025', 'Mar 2021'];
        yield 'cs' => ['cs', '3. 10.', '3. 10. 2025', '3/2021'];
        yield 'de' => ['de', '3.10.', '3.10.2025', '03/2021'];
        yield 'es' => ['es', '3/10', '3/10/2025', '3/2021'];
        yield 'fr' => ['fr', '03/10', '03/10/2025', '03/2021'];
        yield 'ja' => ['ja', '10/3', '2025/10/3', '2021/3'];
    }

    /**
     * A list of times: numbers where a line has no room for the month's name, each language in its own order. English keeps
     * the name, 3/10 is another day in London than in New York.
     */
    #[DataProvider('digits')]
    public function testADayInDigits(string $locale, string $thisYear, string $anotherYear, string $month): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $formatter = new ResultDateFormatter($container->get(TranslatorInterface::class), new MockClock('2026-12-31 12:00:00 UTC'), $container->get(DateLocale::class));
        $shown = static fn (string $day, DatePrecision $precision): string => str_replace(["\u{00A0}", "\u{202F}"], ' ', $formatter->format(new DateTimeImmutable($day, new DateTimeZone('UTC')), $precision, ResultDateFormatter::STYLE_DIGITS, $locale));

        self::assertSame($thisYear, $shown('2026-10-03', DatePrecision::Day));
        self::assertSame($anotherYear, $shown('2025-10-03', DatePrecision::Day));
        self::assertSame($month, $shown('2021-03-01', DatePrecision::Month));
        self::assertStringStartsWith('2021', $shown('2021-01-01', DatePrecision::Year));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function localeCodes(): iterable
    {
        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            yield $locale => [$locale];
        }
    }

    /**
     * Nothing changes for a result that knows its day: `result_date()` prints what `|date('d.m.Y')` (in English the same
     * day as "15 Mar 2021") and `|format_date('medium')` print - also for a result saved with a time of day through the API, which Twig moves
     * into its own zone.
     */
    #[DataProvider('localeCodes')]
    public function testADayIsWrittenExactlyAsTheTemplatesWroteIt(string $locale): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);
        $translator = self::getContainer()->get(LocaleAwareInterface::class);
        $translator->setLocale($locale);
        \Locale::setDefault($locale);

        try {
            foreach (['2021-03-15 00:00:00', '2021-12-31 23:30:00', '2024-02-29 10:00:00'] as $moment) {
                $date = new DateTimeImmutable($moment, new DateTimeZone('UTC'));

                self::assertSame(
                    $twig->createTemplate(($locale === 'en' ? "{{ date|format_date('medium') }}" : "{{ date|date('d.m.Y') }}") . "|{{ date|format_date('medium') }}|{{ date|date('Y-m-d') }}")->render(['date' => $date]),
                    $twig->createTemplate("{{ result_date(date) }}|{{ result_date(date, null, 'medium') }}|{{ result_date_machine(date) }}")->render(['date' => $date]),
                    $locale . ' ' . $moment,
                );
            }

            $twigMonth = $twig->createTemplate("{{ result_date(date, precision) }}")->render(['date' => new DateTimeImmutable('2021-03-01'), 'precision' => DatePrecision::Month]);
            self::assertStringContainsString('2021', $twigMonth);
            self::assertStringNotContainsString('01', $twigMonth);
        } finally {
            $translator->setLocale('en');
            \Locale::setDefault('en');
        }
    }
}
