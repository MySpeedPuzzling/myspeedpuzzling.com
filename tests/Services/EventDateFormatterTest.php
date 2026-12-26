<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\DateLocale;
use SpeedPuzzling\Web\Services\EventDateFormatter;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EventDateFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, null|string, string}>
     */
    public static function provideDates(): iterable
    {
        yield 'en one day' => ['en', '2026-10-24 10:00', '2026-10-24 18:00', '24 Oct'];
        yield 'en no end' => ['en', '2026-10-24 10:00', null, '24 Oct'];
        yield 'en same month' => ['en', '2026-10-10 09:00', '2026-10-11 17:00', '10–11 Oct'];
        yield 'en across months' => ['en', '2026-10-30 09:00', '2026-11-02 17:00', '30 Oct – 2 Nov'];
        yield 'en next year' => ['en', '2027-01-10 09:00', null, '10 Jan 2027'];
        yield 'fr same month, day first' => ['fr', '2026-10-10 09:00', '2026-10-11 17:00', '10–11 oct.'];
        yield 'cs one day' => ['cs', '2026-10-24 10:00', null, '24. 10.'];
        yield 'de same month' => ['de', '2026-10-10 09:00', '2026-10-11 17:00', '10.–11. Okt.'];
        yield 'ja same month' => ['ja', '2026-10-10 09:00', '2026-10-11 17:00', '10月10日–11日'];

        // Not this year: the month and the year are written once too
        yield 'en same month, next year' => ['en', '2027-02-06 09:00', '2027-02-07 17:00', '6–7 Feb 2027'];
        yield 'cs same month, next year' => ['cs', '2027-02-06 09:00', '2027-02-07 17:00', '6.–7. 2. 2027'];
        yield 'de same month, next year' => ['de', '2027-02-06 09:00', '2027-02-07 17:00', '6.–7. Feb. 2027'];
        yield 'es same month, next year' => ['es', '2027-02-06 09:00', '2027-02-07 17:00', '6–7 feb 2027'];
        yield 'fr same month, next year' => ['fr', '2027-02-06 09:00', '2027-02-07 17:00', '6–7 févr. 2027'];
        yield 'ja same month, next year' => ['ja', '2027-02-06 09:00', '2027-02-07 17:00', '2027年2月6日–7日'];
        yield 'en across months, next year' => ['en', '2027-02-27 09:00', '2027-03-01 17:00', '27 Feb – 1 Mar 2027'];
        yield 'de across months, next year' => ['de', '2027-02-27 09:00', '2027-03-01 17:00', '27. Feb. – 1. März 2027'];
        yield 'ja across months, next year' => ['ja', '2027-02-27 09:00', '2027-03-01 17:00', '2027年2月27日–3月1日'];
        yield 'en across years' => ['en', '2026-12-30 09:00', '2027-01-02 17:00', '30 Dec 2026 – 2 Jan 2027'];
    }

    #[DataProvider('provideDates')]
    public function testCompactDays(string $locale, string $from, null|string $to, string $expected): void
    {
        $formatter = self::formatter(new IdentityTranslator());

        self::assertSame($expected, $formatter->format(
            new DateTimeImmutable($from),
            $to !== null ? new DateTimeImmutable($to) : null,
            $locale,
        ));
    }

    public function testThePageLocaleByDefault(): void
    {
        $translator = new IdentityTranslator();
        $translator->setLocale('de');
        $formatter = self::formatter($translator);

        self::assertSame('24. Okt.', $formatter->format(new DateTimeImmutable('2026-10-24 10:00')));
    }

    private static function formatter(TranslatorInterface $translator): EventDateFormatter
    {
        return new EventDateFormatter(
            new MockClock(new DateTimeImmutable('2026-10-03 12:00:00')),
            $translator,
            new EventsPageDates($translator),
            new DateLocale(new RequestStack()),
        );
    }
}
