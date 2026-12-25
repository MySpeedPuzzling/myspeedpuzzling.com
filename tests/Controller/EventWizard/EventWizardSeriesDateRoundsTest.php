<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\EventWizard;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FormField;

/**
 * Each date's rounds on the series' "Dates and rounds" (creation-wizard.md "Each date's rounds"): "Rounds on each date"
 * is a template of one or more rounds that fills every date of the list, where a date's rounds are changed, removed or
 * added one by one - an individual round in the morning and a pairs round in the afternoon, and a date that differs.
 * Then the series page's "Rounds & times" (one tap to a round's edit form and back) and "Add round".
 */
final class EventWizardSeriesDateRoundsTest extends WebTestCase
{
    private const string ORGANISER = PlayerFixture::PLAYER_REGULAR;

    /** Three picked Saturdays: an individual round at 11:00 (60 min) and a pairs round at 14:00 (90 min) on each */
    private const array TWO_ROUNDS = [
        'how' => 'pick',
        'dates' => '16.01.2027; 23.01.2027; 30.01.2027',
        'namePattern' => 'Virtual Cup {date}',
        'withRounds' => '1',
        'category' => 'solo',
        'minutesLimit' => '60',
        'startTime' => '11:00',
        'moreRounds' => [
            ['category' => 'duo', 'minutesLimit' => '90', 'startTime' => '14:00'],
        ],
    ];

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheTemplateFillsEveryDateAndEachDateIsChangedOnItsOwn(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $seriesId = $this->startSeries();

        $crawler = $this->browser->request('GET', $this->datesUrl($seriesId));
        self::assertResponseIsSuccessful();

        // Every date starts with the template's two rounds, earliest first
        foreach (['2027-01-16', '2027-01-23', '2027-01-30'] as $day) {
            self::assertCount(2, $crawler->filter('[data-dates-item="' . $day . '"] [data-round-rows-target="list"] > [data-round-row]'));
            self::assertSame('solo', $crawler->filter('select[name="date_rounds[' . $day . '][0][category]"] option[selected]')->attr('value'));
            self::assertSame('11:00', $crawler->filter('input[name="date_rounds[' . $day . '][0][startTime]"]')->attr('value'));
            self::assertSame('duo', $crawler->filter('select[name="date_rounds[' . $day . '][1][category]"] option[selected]')->attr('value'));
            self::assertSame('14:00', $crawler->filter('input[name="date_rounds[' . $day . '][1][startTime]"]')->attr('value'));
        }

        // The organiser's changes: the first date's pairs round becomes a teams round at 15:00, the second date keeps only
        // its individual round, the third gets an evening round too
        $values = $this->previewValues($crawler);
        $rounds = self::dateRounds($values);
        $rounds['2027-01-16'][1] = ['category' => 'team', 'startTime' => '15:00', 'minutesLimit' => '120', 'teamSize' => '4'];
        unset($rounds['2027-01-23'][1]);
        // Added last but earliest: it becomes "Solo 1"
        $rounds['2027-01-30']['17000'] = ['category' => 'solo', 'startTime' => '09:00', 'minutesLimit' => '45', 'teamSize' => ''];
        $values['date_rounds'] = $rounds;

        $this->browser->request('POST', $this->datesUrl($seriesId), $values);
        self::assertResponseRedirects('/en/new-event/series/' . $seriesId . '/review', 303);

        self::assertSame([
            ['2027-01-16', '11:00', 'solo', 60, null, 'Solo'],
            ['2027-01-16', '15:00', 'team', 120, 4, 'Teams'],
            ['2027-01-23', '11:00', 'solo', 60, null, 'Solo'],
            ['2027-01-30', '09:00', 'solo', 45, null, 'Solo 1'],
            ['2027-01-30', '11:00', 'solo', 60, null, 'Solo 2'],
            ['2027-01-30', '14:00', 'duo', 90, null, 'Pairs'],
        ], $this->roundsOf($seriesId));

        // Review lists every round of each date
        $crawler = $this->browser->request('GET', '/en/new-event/series/' . $seriesId . '/review');
        self::assertCount(6, $crawler->filter('[data-event-wizard-review-round]'));

        // The same list sent again creates nothing twice
        $this->browser->request('POST', $this->datesUrl($seriesId), $values);
        self::assertCount(6, $this->roundsOf($seriesId));
    }

    public function testADateTakesItsOwnNameAndAnEmptyOneThePatterns(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $seriesId = $this->startSeries();

        $values = $this->previewValues($this->browser->request('GET', $this->datesUrl($seriesId)));
        self::assertIsArray($values['names'] ?? null);
        self::assertSame('Virtual Cup 23 January 2027', $values['names']['2027-01-23']);
        $values['names']['2027-01-16'] = '  Solo 500 - Unboxed ';
        $values['names']['2027-01-23'] = ' ';

        // Kept when the list comes back with an error
        $crawler = $this->browser->request('POST', $this->datesUrl($seriesId), ['selected' => []] + $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Solo 500 - Unboxed', $crawler->filter('input[name="names[2027-01-16]"]')->attr('value'));

        $this->browser->request('POST', $this->datesUrl($seriesId), $values);
        self::assertResponseRedirects();
        self::assertSame(
            ['Solo 500 - Unboxed', 'Virtual Cup 23 January 2027', 'Virtual Cup 30 January 2027'],
            self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT name FROM competition WHERE series_id = :id ORDER BY date_from', ['id' => $seriesId]),
        );
    }

    public function testAWrongRoundComesBackAsSentAndNothingIsCreated(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $seriesId = $this->startSeries();

        $values = $this->previewValues($this->browser->request('GET', $this->datesUrl($seriesId)));
        $rounds = self::dateRounds($values);
        $rounds['2027-01-23'][1]['startTime'] = '25:00';
        $rounds['2027-01-30'][0]['startTime'] = '09:15';
        $rounds['2027-01-30'][1]['minutesLimit'] = '';
        $values['date_rounds'] = $rounds;

        $crawler = $this->browser->request('POST', $this->datesUrl($seriesId), $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM competition WHERE series_id = :id', $seriesId));

        // The wrong fields are marked, the rest kept as typed
        self::assertSame('25:00', $crawler->filter('input[name="date_rounds[2027-01-23][1][startTime]"]')->attr('value'));
        self::assertStringContainsString('is-invalid', (string) $crawler->filter('input[name="date_rounds[2027-01-23][1][startTime]"]')->attr('class'));
        self::assertStringContainsString('is-invalid', (string) $crawler->filter('input[name="date_rounds[2027-01-30][1][minutesLimit]"]')->attr('class'));
        // The field names its own words, one line per refusal
        $limit = $crawler->filter('input[name="date_rounds[2027-01-30][1][minutesLimit]"]');
        self::assertSame('true', $limit->attr('aria-invalid'));
        self::assertSame('Type the time limit in minutes.', trim($crawler->filter('#' . (string) $limit->attr('aria-describedby'))->text()));
        self::assertSame('09:15', $crawler->filter('input[name="date_rounds[2027-01-30][0][startTime]"]')->attr('value'));
        self::assertStringNotContainsString('is-invalid', (string) $crawler->filter('input[name="date_rounds[2027-01-16][0][startTime]"]')->attr('class'));

        // An unchecked date's wrong round does not hold the others back
        $values['selected'] = ['2027-01-16'];
        $this->browser->request('POST', $this->datesUrl($seriesId), $values);
        self::assertResponseRedirects();
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM competition WHERE series_id = :id', $seriesId));
        self::assertCount(2, $this->roundsOf($seriesId));
    }

    public function testADateWhoseRoundsWereAllRemovedHasNoneAndAnOlderPageKeepsTheTemplate(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $seriesId = $this->startSeries();

        $values = $this->previewValues($this->browser->request('GET', $this->datesUrl($seriesId)));
        $rounds = self::dateRounds($values);
        unset($rounds['2027-01-16']);
        $values['date_rounds'] = $rounds;
        $values['selected'] = ['2027-01-16'];
        $this->browser->request('POST', $this->datesUrl($seriesId), $values);
        self::assertResponseRedirects();
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM competition WHERE series_id = :id', $seriesId));
        self::assertSame([], $this->roundsOf($seriesId));

        // A page opened before the list had rounds (no date_rounds at all): every date gets the template's rounds
        unset($values['date_rounds'], $values['date_rounds_sent']);
        $values['selected'] = ['2027-01-23'];
        $this->browser->request('POST', $this->datesUrl($seriesId), $values);
        self::assertResponseRedirects();
        self::assertSame([['2027-01-23', '11:00', 'solo', 60, null, 'Solo'], ['2027-01-23', '14:00', 'duo', 90, null, 'Pairs']], $this->roundsOf($seriesId));
    }

    public function testTheNextDatesStartWithEveryRoundOfTheLastDate(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $seriesId = $this->startSeries();
        $this->browser->request('POST', $this->datesUrl($seriesId), $this->previewValues($this->browser->request('GET', $this->datesUrl($seriesId))));
        self::assertResponseRedirects();

        $crawler = $this->browser->request('GET', '/en/new-event/series/' . $seriesId . '/next-dates');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[data-event-wizard-dates-form]')->form();
        self::assertSame('solo', self::value($form->get('category')));
        self::assertSame('11:00', self::value($form->get('startTime')));
        self::assertSame('duo', self::value($form->get('moreRounds[0][category]')));
        self::assertSame('14:00', self::value($form->get('moreRounds[0][startTime]')));
        self::assertSame('90', self::value($form->get('moreRounds[0][minutesLimit]')));
        // Weekly: the next Saturday
        self::assertSame('weekly', self::value($form->get('rule')));
    }

    public function testAWrongTemplateRoundIsRefusedOnTheRulesPage(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $seriesId = $this->startSeries();

        $query = self::TWO_ROUNDS;
        $query['moreRounds'][0]['startTime'] = 'half past';
        $crawler = $this->browser->request('GET', '/en/new-event/series/' . $seriesId . '/dates?' . http_build_query($query));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $crawler->filter('#event-wizard-dates-preview'));
        self::assertStringContainsString('is-invalid', (string) $crawler->filter('input[name="moreRounds[0][startTime]"]')->attr('class'));

        // A round at 2:00 in the night: its own row asks (the start time hint), on the rules page and first under every date (sorted by start)
        $query = self::TWO_ROUNDS;
        $query['moreRounds'][0]['startTime'] = '02:00';
        $crawler = $this->browser->request('GET', '/en/new-event/series/' . $seriesId . '/dates?' . http_build_query($query));
        self::assertResponseIsSuccessful();
        $nightRows = $crawler->filter('[data-round-row][data-controller="start-time-hint"]')->reduce(
            static fn (Crawler $row): bool => $row->filter('[data-start-time-hint-target="alert"]:not([hidden])')->count() === 1,
        );
        self::assertSame(['moreRounds[0][startTime]', 'date_rounds[2027-01-16][0][startTime]', 'date_rounds[2027-01-23][0][startTime]', 'date_rounds[2027-01-30][0][startTime]'], $nightRows->each(
            static fn (Crawler $row): string => (string) $row->filter('[data-start-time-hint-target="field"]')->attr('name'),
        ));
    }

    public function testTheSeriesPageLeadsToEachRoundInOneTapAndBack(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $seriesId = $this->startSeries();
        $values = $this->previewValues($this->browser->request('GET', $this->datesUrl($seriesId)));
        $values['selected'] = ['2027-01-16'];
        $this->browser->request('POST', $this->datesUrl($seriesId), $values);
        $crawler = $this->browser->request('GET', '/en/new-event/series/' . $seriesId . '/review');
        $this->browser->submit($crawler->filter('[data-event-wizard-publish]')->form());
        self::assertResponseRedirects('/en/new-event/series/' . $seriesId . '/done', 303);

        $crawler = $this->browser->request('GET', '/en/manage-series/' . $seriesId);
        self::assertResponseIsSuccessful();
        $links = $crawler->filter('[data-series-round-edit]');
        self::assertCount(2, $links);
        self::assertStringContainsString('11:00', $links->first()->text());
        self::assertStringContainsString('Pairs', $links->last()->text());

        // The pairs round becomes a solo round at 15:00 - from the series page and back to it
        $crawler = $this->browser->request('GET', (string) $links->last()->attr('href'));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="competition_round_form"]')->form();
        // An edition of one day asks the time only
        self::assertTrue($form->has('competition_round_form[startsAtTime]'));
        $this->browser->submit($form, ['competition_round_form[category]' => 'solo', 'competition_round_form[startsAtTime]' => '15:00']);
        self::assertResponseRedirects('/en/manage-series/' . $seriesId);
        self::assertSame([['2027-01-16', '11:00', 'solo', 60, null, 'Solo'], ['2027-01-16', '15:00', 'solo', 90, null, 'Pairs']], $this->roundsOf($seriesId));

        // "Add round" comes back here too
        $crawler = $this->browser->request('GET', '/en/manage-series/' . $seriesId);
        $addLink = (string) $crawler->filter('[data-series-add-round]')->first()->attr('href');
        self::assertStringContainsString('return=', $addLink);
    }

    private function datesUrl(string $seriesId): string
    {
        return '/en/new-event/series/' . $seriesId . '/dates?' . http_build_query(self::TWO_ROUNDS);
    }

    /**
     * The list's form as the browser would send it untouched - every date ticked, each with its rows
     *
     * @return array<string, mixed>
     */
    private function previewValues(Crawler $crawler): array
    {
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#event-wizard-dates-preview form')->form();
        $values = [];
        foreach ($form->getPhpValues() as $key => $value) {
            $values[(string) $key] = $value;
        }
        self::assertArrayHasKey('date_rounds', $values);

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, array<int|string, array<string, string>>>
     */
    private static function dateRounds(array $values): array
    {
        $rounds = [];
        self::assertIsArray($values['date_rounds']);

        foreach ($values['date_rounds'] as $day => $rows) {
            self::assertIsArray($rows);

            foreach ($rows as $index => $row) {
                self::assertIsArray($row);
                $rounds[(string) $day][$index] = array_map(static fn (mixed $field): string => is_string($field) ? $field : '', $row);
            }
        }

        /** @var array<string, array<int|string, array<string, string>>> $rounds */
        return $rounds;
    }

    /**
     * Every round of the series: [day, local start in Prague, category, limit, team size, name], by start
     *
     * @return list<array{string, string, string, int, null|int, string}>
     */
    private function roundsOf(string $seriesId): array
    {
        $rows = $this->database()->fetchAllAssociative(
            'SELECT cr.starts_at, cr.category, cr.minutes_limit, cr.team_size, cr.name FROM competition_round cr JOIN competition c ON c.id = cr.competition_id WHERE c.series_id = :id ORDER BY cr.starts_at',
            ['id' => $seriesId],
        );

        return array_map(static function (array $row): array {
            self::assertIsString($row['starts_at']);
            self::assertIsString($row['category']);
            self::assertIsString($row['name']);
            $local = new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC'))->setTimezone(new DateTimeZone('Europe/Prague'));

            $limit = $row['minutes_limit'];
            $teamSize = $row['team_size'];
            self::assertTrue(is_int($limit) || is_string($limit));
            self::assertTrue($teamSize === null || is_int($teamSize) || is_string($teamSize));

            return [$local->format('Y-m-d'), $local->format('H:i'), $row['category'], (int) $limit, $teamSize !== null ? (int) $teamSize : null, $row['name']];
        }, $rows);
    }

    private function startSeries(): string
    {
        $crawler = $this->browser->request('GET', '/en/new-event/series/basics');
        $this->browser->submit($crawler->filter('form[name="event_wizard_series_basics_form"]')->form(), [
            'event_wizard_series_basics_form[name]' => 'Virtual Cup',
            'event_wizard_series_basics_form[isOnline]' => '0',
            'event_wizard_series_basics_form[location]' => 'Club, Brno',
        ]);
        $location = (string) $this->browser->getResponse()->headers->get('Location');
        self::assertSame(1, preg_match('~/new-event/series/([0-9a-f-]{36})/dates~', $location, $matches), $location);

        return $matches[1];
    }

    private static function value(mixed $field): string
    {
        self::assertInstanceOf(FormField::class, $field);
        $value = $field->getValue();
        self::assertIsString($value);

        return $value;
    }

    private function rowCount(string $sql, string $seriesId): int
    {
        $value = $this->database()->fetchOne($sql, ['id' => $seriesId]);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
