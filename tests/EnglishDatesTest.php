<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\DateLocale;
use SpeedPuzzling\Web\Value\ShortDate;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * English dates are "8 Oct 2026" and "19:30" on every page (DateLocale); the other languages keep their own way, and so
 * do the pages of online events, the displays and the embeds until the events of February 2027 are over (docs/TODO.md).
 */
final class EnglishDatesTest extends KernelTestCase
{
    private const string DATES = "{{ d|format_date('medium') }} | {{ d|format_date('long') }} | {{ d|format_datetime('medium', 'short') }} | {{ d|format_time('short') }}";

    /**
     * @return iterable<string, array{string, null|string, string}>
     */
    public static function provideDates(): iterable
    {
        $english = '8 Oct 2026 | 8 October 2026 | 8 Oct 2026, 19:30 | 19:30';
        $asBefore = 'Oct 8, 2026 | October 8, 2026 | Oct 8, 2026, 7:30 PM | 7:30 PM';

        yield 'a page' => ['en', 'puzzle_detail', $english];
        yield 'no page: an e-mail, a console command' => ['en', null, $english];
        yield 'an online event' => ['en', 'online_venue_page', $asBefore];
        yield 'a display' => ['en', 'competition_display', $asBefore];
        yield 'the projector stopwatch' => ['en', 'round_stopwatch', $asBefore];
        yield 'an embed' => ['en', 'league_embed', $asBefore];
        yield 'analytics studio' => ['en', 'event_analytics_studio', $asBefore];
        yield 'cs' => ['cs', 'puzzle_detail', '8. 10. 2026 | 8. října 2026 | 8. 10. 2026 19:30 | 19:30'];
        yield 'de' => ['de', 'puzzle_detail', '08.10.2026 | 8. Oktober 2026 | 08.10.2026, 19:30 | 19:30'];
        yield 'es' => ['es', 'puzzle_detail', '8 oct 2026 | 8 de octubre de 2026 | 8 oct 2026, 19:30 | 19:30'];
        yield 'fr' => ['fr', 'puzzle_detail', '8 oct. 2026 | 8 octobre 2026 | 8 oct. 2026, 19:30 | 19:30'];
        yield 'ja' => ['ja', 'puzzle_detail', '2026/10/08 | 2026年10月8日 | 2026/10/08 19:30 | 19:30'];
    }

    #[DataProvider('provideDates')]
    public function testTheDateFiltersOfTheTemplates(string $locale, null|string $route, string $expected): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $before = \Locale::getDefault();

        if ($route !== null) {
            $container->get(RequestStack::class)->push(new Request(attributes: ['_route' => $route]));
        }

        try {
            \Locale::setDefault($locale);
            $shown = $container->get(Environment::class)->createTemplate(self::DATES)->render(['d' => new DateTimeImmutable('2026-10-08 19:30', new DateTimeZone('Europe/Prague'))]);
        } finally {
            \Locale::setDefault($before);
        }

        // ICU's thin and no-break spaces
        self::assertSame($expected, str_replace(["\u{00A0}", "\u{202F}"], ' ', $shown));
    }

    public function testAShortDateIsNumbersInTheOtherLanguages(): void
    {
        $moment = new DateTimeImmutable('2026-10-08 09:05', new DateTimeZone('UTC'));

        self::assertSame('8 Oct 2026', ShortDate::day($moment, 'en'));
        self::assertSame('8 Oct 2026, 09:05', ShortDate::dayAndTime($moment, null));
        self::assertSame('08.10.2026', ShortDate::day($moment, 'cs'));
        self::assertSame('08.10.2026 09:05', ShortDate::dayAndTime($moment, 'de'));
    }

    /**
     * Whatever writes a day or a time of day asks DateLocale; these only name a weekday or a month
     */
    public function testEveryFormatterAsksForTheDateLocale(): void
    {
        $namesOnly = ['AddEditionsFormType.php', 'LeagueNightName.php', 'LeagueWizardWeekdays.php', 'CommunityPeriodTwigExtension.php'];
        $own = [];

        foreach (new Finder()->files()->name('*.php')->in(__DIR__ . '/../src') as $file) {
            if (str_contains($file->getContents(), 'IntlDateFormatter(') && !str_contains($file->getContents(), 'DateLocale') && !in_array($file->getFilename(), $namesOnly, true)) {
                $own[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $own, 'Take the locale from ' . DateLocale::class . ': ICU\'s "en" is American.');
    }

    /**
     * "08.10." is August for some readers. A field and an attribute keep the form's own format.
     */
    public function testTemplatesShowNoNumericDates(): void
    {
        $fields = ['edit_competition.html.twig', 'online_moderation/page.html.twig'];
        $numeric = [];

        foreach (new Finder()->files()->name('*.twig')->in(__DIR__ . '/../templates') as $file) {
            if (preg_match("~\|date\('[^']*(?:d\.m|j\. ?n)~", $file->getContents()) === 1 && !in_array($file->getRelativePathname(), $fields, true)) {
                $numeric[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $numeric, 'Use |format_date(\'medium\').');
    }
}
