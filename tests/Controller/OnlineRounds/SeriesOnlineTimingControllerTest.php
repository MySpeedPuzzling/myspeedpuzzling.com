<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The page "Online timing for all dates" of a series (docs/features/online-competitions/venue-parts.md "As built: season")
 */
final class SeriesOnlineTimingControllerTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string SERIES = OrganizationFixture::SERIES_RIVERBEND_VIRTUAL;
    private const string PAGE = '/en/online-series/' . self::SERIES . '/timing';

    public function testOnlyItsOrganisersReachItFromWhereTheyLook(): void
    {
        $browser = self::createClient();
        $this->addDates($browser, 1);

        $browser->request('GET', self::PAGE);
        self::assertResponseRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $name = $browser->request('GET', self::PAGE)->filter('[data-series-online-timing] h2')->first()->text();
        self::assertSame('Online timing for all dates', $name);

        // The series' ⋯ menu and its Dates page, the Online timing page of one of its events
        $crawler = $browser->request('GET', '/en/manage-series/' . self::SERIES);
        $links = $crawler->filter('[data-series-online-timing-link]');
        self::assertSame([self::PAGE, self::PAGE], $links->extract(['href']));
        self::assertSame([$name, $name], $links->each(static fn (Crawler $link): string => trim($link->text())));
        $crawler = $browser->request('GET', '/en/online-competitions/' . OrganizationFixture::EDITION_VIRTUAL_NEXT . '/links');
        self::assertSame([self::PAGE], $crawler->filter('[data-series-online-timing-link]')->extract(['href']));

        // Nothing of it where the events take place in person - and the page itself says so
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::assertCount(0, $browser->request('GET', '/en/manage-series/' . CompetitionSeriesFixture::SERIES_OFFLINE)->filter('[data-series-online-timing-link]'));
        $crawler = $browser->request('GET', '/en/online-series/' . CompetitionSeriesFixture::SERIES_OFFLINE . '/timing');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-season-in-person]'));
        self::assertCount(0, $crawler->filter('input[name="rounds[]"]'));
    }

    public function testTheTickedRoundsAreSetUpAndTheRestSaysWhyNot(): void
    {
        $browser = self::createClient();
        [$first, $second] = $this->addDates($browser, 2);
        $this->addRound($browser, $first['date'], 10, 'minutes_limit = NULL');
        $begun = $this->addRound($browser, $first['date'], -1);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        $boxes = $crawler->filter('input[name="rounds[]"]');
        self::assertSame([$first['round'], $second['round']], $boxes->extract(['value']));
        self::assertCount(2, $crawler->filter('input[name="rounds[]"][checked]'));
        self::assertSame(['started', 'no_time_limit'], $crawler->filter('[data-season-left-alone]')->extract(['data-season-left-alone']));
        self::assertStringContainsString('Set up 2 rounds', $crawler->filter('button[type="submit"][data-checked-count-target]')->text());
        // Without a venue: the simple timer, recorded automatically
        self::assertSame(['none', 'automatic', '0', false], $this->proposed($crawler));
        self::assertCount(0, $crawler->filter('[data-season-same-as]'));
        self::assertStringNotContainsString('passcode', $crawler->filter('[data-season-more]')->text(), 'Without a venue there is no page with a passcode');

        // Nothing ticked, an impossible number of days, a round that is not of this series: refused, nothing written
        $form = $crawler->filter('form[name="online_round_settings_form"]')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['online_round_settings_form']);

        foreach (
            [
            ['rounds' => []] + $values,
            ['online_round_settings_form' => ['unofficialDays' => '999'] + $values['online_round_settings_form']] + $values,
            ['rounds' => [$first['round'], CompetitionSeriesFixture::ROUND_EJJ_69]] + $values,
            ] as $sent
        ) {
            $crawler = $browser->request('POST', self::PAGE, $sent);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(0, $this->countOnlineRounds($browser));
        }

        self::assertCount(1, $crawler->filter('.mng-notice--error'));
        self::assertSame([$first['round']], $crawler->filter('input[name="rounds[]"][checked]')->extract(['value']), 'The ticks come back as they were sent');

        $browser->request('POST', self::PAGE, ['rounds' => [$first['round'], $begun]] + $values);
        self::assertResponseRedirects(self::PAGE, 303);
        $crawler = $browser->followRedirect();
        self::assertStringContainsString('Online timing is on for 1 round. 1 round was left as it was: ', $crawler->filter('body')->text());
        self::assertSame(1, $this->countOnlineRounds($browser));
        // That date has nothing left to set up: folded below, with the way to its settings
        self::assertSame([$second['round']], $crawler->filter('input[name="rounds[]"]')->extract(['value']));
        self::assertCount(1, $crawler->filter('[data-season-settled] [data-season-left-alone="in_use"] a[href*="' . $first['round'] . '"]'));

        // The same form again
        $browser->request('POST', self::PAGE, ['rounds' => [$first['round']]] + $values);
        self::assertResponseRedirects(self::PAGE, 303);
        self::assertStringContainsString('Nothing was changed.', $browser->followRedirect()->filter('body')->text());
        self::assertSame(1, $this->countOnlineRounds($browser));
    }

    public function testTheRestOfTheSeasonIsProposedWhatItsLastRoundGot(): void
    {
        $browser = self::createClient();
        [$first, $second] = $this->addDates($browser, 4);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $values = $browser->request('GET', self::PAGE)->filter('form[name="online_round_settings_form"]')->form()->getPhpValues();
        self::assertIsArray($values['online_round_settings_form']);
        $chosen = ['cameraMode' => 'required', 'confirmation' => 'review', 'allowsLateTimes' => '1', 'unofficialDays' => '3', 'publishesItself' => '1', 'missingPieceRule' => 'penalty_5s'];
        // The "I'm ready" step is on for every round until somebody turns it off (ready-step.md) - here turned off
        self::assertSame('1', $values['online_round_settings_form']['asksReady'] ?? null);
        $sent = $chosen + $values['online_round_settings_form'];
        unset($sent['asksReady']);
        $browser->request('POST', self::PAGE, ['rounds' => [$first['round']], 'online_round_settings_form' => $sent] + $values);
        self::assertFalse($this->database($browser)->fetchOne('SELECT asks_ready FROM online_round WHERE round_id = :round', ['round' => $first['round']]));

        $crawler = $browser->followRedirect();
        self::assertSame(['required', 'review', '3', true], $this->proposed($crawler));
        self::assertCount(1, $crawler->filter('input[name="online_round_settings_form[asksReady]"]:not([checked])'));
        self::assertNotNull($crawler->filter('input[name="online_round_settings_form[missingPieceRule]"][value="penalty_5s"]')->attr('checked'));
        $day = TestClock::now()->modify('+10 days')->format('j F Y');
        self::assertSame('Same as Round, ' . $day, $crawler->filter('[data-season-same-as]')->text());

        // A refused form says what was sent, not where it came from
        $crawler = $browser->request('POST', self::PAGE, ['rounds' => []] + $values);
        self::assertSame(['none', 'automatic', '0', false], $this->proposed($crawler));
        self::assertCount(0, $crawler->filter('[data-season-same-as]'));

        // The last one counts: set up in the same second, the later one of them
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EnableOnlineRound($second['date'], $second['round'], PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(['none', 'automatic', '0', false], $this->proposed($browser->request('GET', self::PAGE)));
        $this->database($browser)->executeStatement("UPDATE online_round SET enabled_at = enabled_at - INTERVAL '1 minute' WHERE round_id = :round", ['round' => $second['round']]);
        self::assertSame(['required', 'review', '3', true], $this->proposed($browser->request('GET', self::PAGE)));
    }

    public function testARoundOfTodayWithoutAStartTimeHasNotBegun(): void
    {
        $browser = self::createClient();
        [$date] = $this->addDates($browser, 1);
        // Stored at noon of its day, which passed three hours ago - and one of the day before
        $this->database($browser)->executeStatement('UPDATE competition_round SET start_time_known = false, starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '3 hours' WHERE id = :id", ['id' => $date['round']]);
        $this->addRound($browser, $date['date'], -1, 'start_time_known = false');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertSame([$date['round']], $crawler->filter('input[name="rounds[]"]')->extract(['value']));
        self::assertSame(['started'], $crawler->filter('[data-season-left-alone]')->extract(['data-season-left-alone']));

        $browser->submit($crawler->filter('form[name="online_round_settings_form"]')->form());
        self::assertSame(1, $this->countOnlineRounds($browser));
    }

    public function testAnOrganisationWithAVenueIsProposedTheCamera(): void
    {
        $browser = self::createClient();
        $this->addDates($browser, 1);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SetUpOnlineVenue(Uuid::uuid7()->toString(), OrganizationFixture::ORGANIZATION_RIVERBEND));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertSame(['required', 'automatic', '14', true], $this->proposed($crawler));
        // Live video with the camera, and the participants see each other (the lounge's puzzle wall - Jan, 2026-12-20; the
        // organiser unticks it)
        self::assertNotNull($crawler->filter('input[name="online_round_settings_form[videoEnabled]"]')->attr('checked'));
        self::assertNotNull($crawler->filter('input[name="online_round_settings_form[participantsSeeEachOther]"]')->attr('checked'));
        self::assertStringContainsString("your venue's page with the passcode", $crawler->filter('[data-season-more]')->text());
    }

    public function testMoreThanTwentyFourDatesComeInTurnsAndCostTheSameStatements(): void
    {
        $browser = self::createClient();
        $this->addDates($browser, 1);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', self::PAGE);
        $this->startCountingQueries($browser);
        $browser->request('GET', self::PAGE);
        $one = $this->queryCount($browser);

        $this->addDates($browser, 26);
        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', self::PAGE);

        self::assertSame($one, $this->queryCount($browser));
        self::assertCount(24, $crawler->filter('[data-season-date]:has(input)'));
        self::assertSame('3 more dates come here once these are set up.', $crawler->filter('[data-season-later]')->text());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function locales(): iterable
    {
        yield 'cs' => ['/online-serie/' . self::SERIES . '/casomira', 'Online časomíra pro všechny termíny'];

        foreach (['de' => 'Online-Zeitmessung für alle Termine', 'es' => 'Cronometraje en línea para todas las fechas', 'fr' => 'Chronométrage en ligne pour toutes les dates', 'ja' => '全日程のオンライン計時'] as $locale => $title) {
            yield $locale => ['/' . $locale . '/online-series/' . self::SERIES . '/timing', $title];
        }
    }

    #[DataProvider('locales')]
    public function testItSpeaksEveryLanguage(string $page, string $title): void
    {
        $browser = self::createClient();
        $this->addDates($browser, 1);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', $page);

        self::assertResponseIsSuccessful();
        self::assertSame($title, $crawler->filter('[data-series-online-timing] h2')->first()->text());
        self::assertStringNotContainsString('online_rounds.', $crawler->filter('[data-series-online-timing]')->html());
    }

    /**
     * @return array{mixed, mixed, mixed, bool} camera, results, days for a late time ('0' = "Allow late times" No), publishing by itself
     */
    private function proposed(Crawler $crawler): array
    {
        $form = $crawler->filter('form[name="online_round_settings_form"]')->form();
        $values = $form->getPhpValues()['online_round_settings_form'];
        self::assertIsArray($values);

        return [$values['cameraMode'], $values['confirmation'], isset($values['allowsLateTimes']) ? $values['unofficialDays'] : '0', isset($values['publishesItself'])];
    }

    /**
     * @return list<array{date: string, round: string}>
     */
    private function addDates(KernelBrowser $browser, int $count): array
    {
        $dates = [];

        for ($date = 0; $date < $count; $date++) {
            $id = Uuid::uuid7()->toString();
            $inDays = 10 + $date;
            $this->database($browser)->executeStatement(
                "INSERT INTO competition (id, name, slug, is_online, series_id, is_draft) VALUES (:id, :name, :id, true, :series, true)",
                ['id' => $id, 'name' => 'Date ' . $inDays, 'series' => self::SERIES],
            );
            $dates[] = ['date' => $id, 'round' => $this->addRound($browser, $id, $inDays)];
        }

        return $dates;
    }

    private function addRound(KernelBrowser $browser, string $competitionId, int $inDays, string $set = 'minutes_limit = 60'): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database($browser)->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) VALUES (:id, :competition, 'Round', 60, " . TestClock::SQL_NOW . " + INTERVAL '{$inDays} days', :id, 'solo')",
            ['id' => $id, 'competition' => $competitionId],
        );
        $this->database($browser)->executeStatement("UPDATE competition_round SET {$set} WHERE id = :id", ['id' => $id]);

        return $id;
    }

    private function countOnlineRounds(KernelBrowser $browser): mixed
    {
        return $this->database($browser)->fetchOne(
            'SELECT COUNT(*) FROM online_round JOIN competition_round r ON r.id = online_round.round_id JOIN competition c ON c.id = r.competition_id WHERE c.series_id IN (:series, :other)',
            ['series' => self::SERIES, 'other' => CompetitionSeriesFixture::SERIES_EJJ],
        );
    }

    private function database(KernelBrowser $browser): Connection
    {
        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);

        return $connection;
    }
}
