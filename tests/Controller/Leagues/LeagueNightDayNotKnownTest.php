<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A league night whose day is not known yet (docs/features/leagues/README.md "A night whose day is not known yet",
 * RoundDay): its stored start is its week's first day, which is never shown as the night's day - every page says
 * "Week of …" instead, and the organiser is shown how to set the day. Week 5 of the Brookfield pairs league (both
 * venues, both divisions - one local day) is turned into such nights here.
 */
final class LeagueNightDayNotKnownTest extends WebTestCase
{
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PAIRS = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testItsWeekStandsForItsDayOnEveryPage(): void
    {
        $roundId = LeagueFixture::round('a', 'relaxed', 5);
        $local = $this->unknownDays([
            LeagueFixture::round('a', 'competitive', 5),
            LeagueFixture::round('b', 'competitive', 5),
            $roundId,
            LeagueFixture::round('b', 'relaxed', 5),
        ]);
        // The made-up day as a night's day would be written (en-GB: "Sun 11 Dec", "Sun, 11 Dec")
        $madeUp = [$local->format('D j M'), $local->format('D, j M')];
        $weekOf = $local->format('j M');
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        // The weeks page: the day box is the week as a range (dashed), the date field is empty, setting it is one tap away
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        self::assertResponseIsSuccessful();
        $night = $page->filter(sprintf('[data-league-week-round="%s"]', $roundId));
        $lastDay = $local->modify('+6 days');
        self::assertSame($local->format('D') . '–' . $lastDay->format('D'), $night->filter('.mng-day--week .mng-day-name')->text());
        self::assertSame($local->format('j') . '–' . $lastDay->format('j'), $night->filter('.mng-day--week .mng-day-date')->text());
        self::assertSame('', $night->filter('[data-league-week-round-day]')->attr('value'));
        self::assertSame('Not known yet', $night->filter('[data-league-week-round-day]')->attr('placeholder'));
        self::assertSame('#night-' . $roundId . '-day', $night->filter(sprintf('[data-league-set-day="%s"]', $roundId))->attr('href'));
        self::assertCount(1, $night->filter('#night-' . $roundId . '-day'));
        self::assertStringContainsString('week of ' . $weekOf, $night->text());
        $this->assertNoMadeUpDay($madeUp, (string) $this->browser->getResponse()->getContent(), 'weeks page');

        // The overview
        $this->browser->request('GET', self::PAIRS);
        self::assertResponseIsSuccessful();
        $this->assertNoMadeUpDay($madeUp, (string) $this->browser->getResponse()->getContent(), 'overview');

        // The puzzle plan
        $this->browser->request('GET', self::PAIRS . '/puzzle-plan');
        self::assertResponseIsSuccessful();
        $this->assertNoMadeUpDay($madeUp, (string) $this->browser->getResponse()->getContent(), 'puzzle plan');

        // The round's form asks whether the day is still not known
        $form = $this->browser->request('GET', '/en/edit-event-round/' . $roundId);
        self::assertResponseIsSuccessful();
        self::assertNotNull($form->filter('input[name$="[dayUnknown]"]')->attr('checked'));
        // round_day_unknown_controller.js writes the words of this name: only they are its target, the star stands beside them
        self::assertSame('Week starts on', $form->filter('label.field-label.required[for$="_startsAt"] [data-round-day-unknown-target="label"]')->text());
        self::assertCount(1, $form->filter('label[for$="_startsAt"] .field-star'));

        // The public league page: the week is played (its last day is over) but not counted yet - said by its week
        $public = $this->browser->request('GET', '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('was played in the week of ' . $weekOf, $public->text());
        $this->assertNoMadeUpDay($madeUp, (string) $this->browser->getResponse()->getContent(), 'public league page');

        // The edition page and the round's results page
        $slugs = $this->database->fetchAssociative('SELECT cs.slug AS series, c.slug AS edition, cr.slug AS round FROM competition_round cr JOIN competition c ON c.id = cr.competition_id JOIN competition_series cs ON cs.id = c.series_id WHERE cr.id = :id', ['id' => $roundId]);
        self::assertIsArray($slugs);
        [$series, $editionSlug, $roundSlug] = [$slugs['series'], $slugs['edition'], $slugs['round']];
        self::assertIsString($series);
        self::assertIsString($editionSlug);
        $edition = $this->browser->request('GET', sprintf('/en/series/%s/%s', $series, $editionSlug));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Week of ' . $weekOf, $edition->filter('#round-' . $roundId)->text());
        $this->assertNoMadeUpDay($madeUp, (string) $this->browser->getResponse()->getContent(), 'edition page');

        if (is_string($roundSlug)) {
            $results = $this->browser->request('GET', sprintf('/en/series/%s/%s/results/%s', $series, $editionSlug, $roundSlug));
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Week of ' . $weekOf, $results->text());
        }
    }

    public function testTheOrganiserSetsTheDayOnTheWeeksPage(): void
    {
        $roundId = LeagueFixture::round('a', 'relaxed', 5);
        // The other division of the same evening, its day not known either
        $competitive = LeagueFixture::round('a', 'competitive', 5);
        $local = $this->unknownDays([$roundId, $competitive]);
        $competitiveTime = substr($this->localStart($competitive)[0], 11);
        $night = sprintf('[data-league-week-round="%s"]', $roundId);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        // Only a new time: the day stays not known, the week's first day at that time
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        $form = $page->filter('[data-league-weeks-save]')->form();
        $form[(string) $page->filter($night . ' [data-league-week-round-time]')->attr('name')] = '20:15';
        $this->browser->submit($form);
        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);
        self::assertSame([$local->format('Y-m-d') . ' 20:15', false], $this->localStart($roundId));

        // A day of its week picked: the day is known from now on - and the other division's, offered ticked, follows
        $page = $this->browser->followRedirect();
        self::assertNotNull($page->filter(sprintf('%s [data-league-week-round-also-move="%s"] input', $night, $competitive))->attr('checked'));
        self::assertStringContainsString('Same day for Competitive too (week of ' . $local->format('j M'), $page->filter(sprintf('%s [data-league-week-round-also-move="%s"]', $night, $competitive))->text());
        $form = $page->filter('[data-league-weeks-save]')->form();
        $picked = $local->modify('+2 days')->format('Y-m-d');
        $form[(string) $page->filter($night . ' [data-league-week-round-day]')->attr('name')] = $picked;
        $this->browser->submit($form);
        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);
        self::assertSame([$picked . ' 20:15', true], $this->localStart($roundId));
        self::assertSame([$picked . ' ' . $competitiveTime, true], $this->localStart($competitive));
        $after = $this->browser->followRedirect();
        // Each night named by its place (else its event) and division
        self::assertStringContainsString(' Relaxed is now on ', $after->text());
        self::assertStringContainsString(' Competitive is now on ', $after->text());
        self::assertSame($picked, $after->filter($night . ' [data-league-week-round-day]')->attr('value'));
        self::assertCount(0, $after->filter(sprintf('[data-league-set-day="%s"]', $roundId)));
    }

    /**
     * @param list<string> $roundIds
     *
     * @return DateTimeImmutable the local day the rounds start on (all on one day, America/Chicago)
     */
    private function unknownDays(array $roundIds): DateTimeImmutable
    {
        $this->database->executeStatement('UPDATE competition_round SET day_known = false WHERE id::text IN (:ids)', ['ids' => $roundIds], ['ids' => \Doctrine\DBAL\ArrayParameterType::STRING]);
        $startsAt = $this->database->fetchOne('SELECT starts_at FROM competition_round WHERE id = :id', ['id' => $roundIds[0]]);
        self::assertIsString($startsAt);

        return new DateTimeImmutable($startsAt, new DateTimeZone('UTC'))->setTimezone(new DateTimeZone('America/Chicago'))->setTime(0, 0);
    }

    /**
     * @return array{string, bool} the local start ("Y-m-d H:i", America/Chicago) and whether its day is known
     */
    private function localStart(string $roundId): array
    {
        $row = $this->database->fetchAssociative('SELECT starts_at, day_known FROM competition_round WHERE id = :id', ['id' => $roundId]);
        self::assertIsArray($row);
        self::assertIsString($row['starts_at']);

        return [new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC'))->setTimezone(new DateTimeZone('America/Chicago'))->format('Y-m-d H:i'), (bool) $row['day_known']];
    }

    /**
     * @param list<string> $madeUp
     */
    private function assertNoMadeUpDay(array $madeUp, string $html, string $surface): void
    {
        $text = html_entity_decode(strip_tags($html));

        foreach ($madeUp as $day) {
            // A week's own first day ("Week 5 from Wed, 7 Oct") dates the week, not a night
            $text = str_replace('from ' . $day, '', $text);
        }

        foreach ($madeUp as $day) {
            self::assertStringNotContainsString($day, $text, sprintf('The %s writes the week\'s first day as the night\'s day.', $surface));
        }
    }
}
