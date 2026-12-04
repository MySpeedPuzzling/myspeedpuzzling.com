<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsTableScoring;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The league path of the event wizard (docs/features/competitions-management/creation-wizard.md "A league"): the
 * "A league" card, the organiser's own shape end to end (2 places on Monday and Tuesday, 6 weeks, 2 groups, 2 sides,
 * best 5 of 6 dropped at the end, 90 minutes + 10 s per piece, a pool of 6 puzzles), a solo weekly league at one
 * place of an organization, a points league, going back / sending again never duplicates, and who may open it.
 * Made-up names only.
 */
final class LeagueWizardTest extends WebTestCase
{
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    // A Monday after the frozen test clock (2026-10-14)
    private const string FIRST_NIGHT = '2026-11-02';

    /**
     * Banned words: the organiser never reads the internal model's words on the wizard's pages
     */
    private const array INTERNAL_WORDS = ['edition', 'leg', 'entrant', 'standing', 'rival', 'round'];

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheWizardsOwnTextsNeverUseTheInternalWords(): void
    {
        $translator = self::getContainer()->get('translator');
        $checked = 0;

        foreach ($translator->getCatalogue('en')->all('messages') as $key => $text) {
            if (str_starts_with($key, 'league_wizard.') === false) {
                continue;
            }

            $checked++;
            self::assertIsString($text);

            // "series" too: the organiser's own home may be one (its name is shown), the wizard never calls it so
            foreach ([...self::INTERNAL_WORDS, 'series'] as $word) {
                self::assertDoesNotMatchRegularExpression('/\b' . $word . 's?\b/ui', $text, $key);
            }
        }

        self::assertGreaterThan(100, $checked);
    }

    public function testTheEntryOffersALeagueAndOpensTheLeagueWizard(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', '/en/new-event');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#event-wizard-kind-league'));
        self::assertStringContainsString('The same teams come back every week', $crawler->filter('label[for="event-wizard-kind-league"]')->text());
        // The existing cards stay where they were, the most common one still chosen
        self::assertNotNull($crawler->filter('#event-wizard-kind-one_round')->attr('checked'));

        $this->browser->request('GET', '/en/new-event?kind=league&organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertResponseRedirects('/en/league-wizard?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND);
    }

    public function testTheOrganisersShapeFromStartToPublish(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        // 1. Name and players - a page of its own (a new draft series behind it)
        $crawler = $this->browser->request('GET', '/en/league-wizard');
        self::assertResponseIsSuccessful();
        $this->assertNoInternalWords($crawler);
        $basics = $this->values($crawler, 'form[data-league-wizard-basics]');
        $basics = $this->fill($basics, [
            'name' => 'Lakeside Puzzle League',
            'category' => RoundCategory::Team->value,
            'home' => 'new',
        ]);
        $this->post('/en/league-wizard', $basics);
        self::assertResponseStatusCodeSame(303);
        $leagueId = $this->leagueId('Lakeside Puzzle League');
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/places');

        // The same page sent twice: still one league
        $this->post('/en/league-wizard', $basics);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/places');
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM league WHERE name = 'Lakeside Puzzle League'"));
        $seriesId = $this->database->fetchOne('SELECT series_id::text FROM league WHERE id = :id', ['id' => $leagueId]);
        self::assertIsString($seriesId);
        self::assertTrue((bool) $this->database->fetchOne('SELECT is_draft FROM competition_series WHERE id = :id', ['id' => $seriesId]));

        // 2. Where and when
        $places = $this->placesUrl($leagueId);
        $crawler = $this->browser->request('GET', $places);
        self::assertResponseIsSuccessful();
        $this->assertNoInternalWords($crawler);
        $form = $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [
                ['name' => 'Harbour Hall', 'weekday' => '1', 'startTime' => '19:00', 'side' => 'North'],
                ['name' => 'Pine Street Library', 'weekday' => '2', 'startTime' => '18:30', 'side' => 'South'],
            ],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '6',
            'minutesLimit' => '90',
            'awardsNight' => '1',
            'hasDivisions' => '1',
            'divisions' => ['Competitive', 'Development'],
            'sides' => '1',
        ]);
        $this->post($places, $form);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');

        $this->assertShape($leagueId, events: 2, rounds: 24, weeks: 6);
        self::assertSame(['Competitive', 'Development'], $this->database->fetchFirstColumn('SELECT name FROM league_division WHERE league_id = :id ORDER BY position', ['id' => $leagueId]));
        self::assertSame(['North', 'South'], $this->database->fetchFirstColumn('SELECT name FROM league_group WHERE league_id = :id ORDER BY position', ['id' => $leagueId]));
        self::assertSame([90], array_map(self::toInt(...), $this->database->fetchFirstColumn(
            'SELECT DISTINCT cr.minutes_limit FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id',
            ['id' => $leagueId],
        )));
        // Every week: both places, both groups; Monday and Tuesday nights of the same week
        self::assertSame([4], array_map(self::toInt(...), $this->database->fetchFirstColumn(
            'SELECT DISTINCT COUNT(*) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id GROUP BY lw.id',
            ['id' => $leagueId],
        )));
        // Each place = one draft event of the new series, with the awards night as its last day
        $events = $this->database->fetchAllAssociative(
            'SELECT name, is_draft, series_id::text AS series_id, date_from::date::text AS date_from, date_to::date::text AS date_to FROM competition WHERE series_id = :series ORDER BY date_from',
            ['series' => $seriesId],
        );
        self::assertSame([
            ['name' => 'Lakeside Puzzle League - Harbour Hall', 'is_draft' => true, 'series_id' => $seriesId, 'date_from' => '2026-11-02', 'date_to' => '2026-12-14'],
            ['name' => 'Lakeside Puzzle League - Pine Street Library', 'is_draft' => true, 'series_id' => $seriesId, 'date_from' => '2026-11-03', 'date_to' => '2026-12-15'],
        ], $events);

        // Sending the nights again (another tab, the back button) creates nothing
        $this->post($places, $form);
        $this->assertShape($leagueId, events: 2, rounds: 24, weeks: 6);
        $crawler = $this->browser->request('GET', $places);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-league-wizard-places-done]'));
        $this->assertNoInternalWords($crawler);

        // 3. How results add up - the strategies come from the registries, "Other ways to score" opens the rules form
        $scoring = '/en/league-wizard/' . $leagueId . '/scoring';
        $crawler = $this->browser->request('GET', $scoring);
        self::assertResponseIsSuccessful();
        $this->assertNoInternalWords($crawler);
        self::assertGreaterThan(1, $crawler->filter('[data-league-wizard-strategy]')->count());
        self::assertSame('/en/manage-league/' . $leagueId . '/settings', $crawler->filter('[data-league-wizard-other-ways]')->attr('href'));
        // Proposed: all but one night count
        self::assertSame('5', $crawler->filter('input[name$="[bestOf]"]')->attr('value'));
        $this->post($scoring, $this->fill($this->values($crawler, 'form[data-league-wizard-scoring]'), [
            'bestOf' => '5',
            'dropTiming' => BestNCountPolicy::AT_END,
            'penaltySecondsPerPiece' => '10',
        ]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/puzzles');
        $rules = $this->rules($leagueId);
        self::assertSame(BestNCountPolicy::KEY, $rules['count']['key']);
        self::assertSame(5, $rules['count']['params']['n']);
        self::assertSame(BestNCountPolicy::AT_END, $rules['count']['params']['dropTiming']);
        self::assertSame(10, $rules['penaltySecondsPerPiece']);

        // 4. A pool of 6 puzzles the teams rotate through, in both groups
        $puzzles = '/en/league-wizard/' . $leagueId . '/puzzles';
        $crawler = $this->browser->request('GET', $puzzles);
        self::assertResponseIsSuccessful();
        $this->assertNoInternalWords($crawler);
        self::assertCount(2, $crawler->filter('[data-league-wizard-puzzle-group]'));
        $pool = $this->pool([
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_01],
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_02],
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_03],
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_04],
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_05],
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_1000_01],
        ]);
        $puzzleForm = $this->fill($this->values($crawler, 'form[data-league-wizard-puzzles]'), [
            'groups' => [
                ['mode' => 'pool', 'pool' => $pool],
                ['mode' => 'pool', 'pool' => $pool],
            ],
        ]);
        $this->post($puzzles, $puzzleForm);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/teams');
        $this->assertPool($leagueId, 6);

        // Sent again: still 6 per night, nothing added twice
        $this->post($puzzles, $puzzleForm);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/teams');
        $this->assertPool($leagueId, 6);
        $crawler = $this->browser->request('GET', $puzzles);
        self::assertNotNull($crawler->filter('[data-league-wizard-puzzle-group="0"] input[value="pool"]')->attr('checked'));
        self::assertCount(2, $crawler->filter('[data-league-wizard-pool-adds]'));

        // Back on the step, one more puzzle for the first group: it joins that group's pool, the other group keeps its 6
        $this->post($puzzles, $this->fill($this->values($crawler, 'form[data-league-wizard-puzzles]'), [
            'groups' => [
                ['mode' => 'pool', 'pool' => $this->pool([[ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_1000_02]])],
                ['mode' => 'pool', 'pool' => []],
            ],
        ]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/teams');
        self::assertSame([['Competitive', 7], ['Development', 6]], array_map(
            static fn (array $row): array => [$row['name'], self::toInt($row['puzzles'])],
            $this->database->fetchAllAssociative(
                'SELECT DISTINCT d.name, d.position, (SELECT COUNT(*) FROM competition_round_puzzle crp WHERE crp.round_id = lwr.round_id) AS puzzles
                FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN league_division d ON d.id = lwr.league_division_id WHERE lw.league_id = :id ORDER BY d.position',
                ['id' => $leagueId],
            ),
        ));

        // 5. Bring your teams - a link to the league's roster import, nothing nested
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/teams');
        self::assertResponseIsSuccessful();
        $this->assertNoInternalWords($crawler);
        self::assertSame('/en/manage-league/' . $leagueId . '/roster', $crawler->filter('[data-league-wizard-roster]')->attr('href'));

        // 6. Check and publish - the series, both events and the league at once
        $review = '/en/league-wizard/' . $leagueId . '/review';
        $crawler = $this->browser->request('GET', $review);
        self::assertResponseIsSuccessful();
        $this->assertNoInternalWords($crawler);
        self::assertStringContainsString('Puzzles set for 24 of 24 nights', $crawler->filter('[data-league-wizard-review]')->text());
        $this->browser->submit($crawler->filter('form[data-league-wizard-publish]')->form());
        self::assertResponseRedirects('/en/manage-league/' . $leagueId);
        self::assertTrue((bool) $this->database->fetchOne('SELECT published_at IS NOT NULL FROM league WHERE id = :id', ['id' => $leagueId]));
        self::assertFalse((bool) $this->database->fetchOne('SELECT is_draft FROM competition_series WHERE id = :id', ['id' => $seriesId]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition WHERE series_id = :id AND is_draft', ['id' => $seriesId]));
    }

    public function testASoloWeeklyLeagueAtOnePlaceOfAnOrganization(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', '/en/league-wizard?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertResponseIsSuccessful();
        $this->post('/en/league-wizard?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, $this->fill($this->values($crawler, 'form[data-league-wizard-basics]'), [
            'name' => 'Riverbend Thursday Solo',
            'category' => RoundCategory::Solo->value,
            'home' => 'organization:' . OrganizationFixture::ORGANIZATION_RIVERBEND,
        ]));
        $leagueId = $this->leagueId('Riverbend Thursday Solo');
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND, $this->database->fetchOne('SELECT organization_id::text FROM league WHERE id = :id', ['id' => $leagueId]));

        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));
        $this->post($this->placesUrl($leagueId), $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [['name' => 'Riverside Community Room', 'weekday' => '4', 'startTime' => '18:00']],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '4',
            'minutesLimit' => '60',
            'hasDivisions' => '0',
        ]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');
        $this->assertShape($leagueId, events: 1, rounds: 4, weeks: 4);
        // A one-time event of the organization, named as the league, at the place; Thursday of each week
        $event = $this->database->fetchAssociative(
            "SELECT c.name, c.location, c.organization_id::text AS organization_id, c.is_draft, c.series_id FROM competition c WHERE c.id = (SELECT cr.competition_id FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id LIMIT 1)",
            ['id' => $leagueId],
        );
        self::assertSame(['name' => 'Riverbend Thursday Solo', 'location' => 'Riverside Community Room', 'organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'is_draft' => true, 'series_id' => null], $event);
        self::assertSame(['Week 1', 'Week 2', 'Week 3', 'Week 4'], $this->database->fetchFirstColumn(
            "SELECT cr.name FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id ORDER BY lw.position",
            ['id' => $leagueId],
        ));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league_division WHERE league_id = :id', ['id' => $leagueId]));

        // One puzzle each week: two from the catalogue, one new, one later
        $puzzles = '/en/league-wizard/' . $leagueId . '/puzzles';
        $crawler = $this->browser->request('GET', $puzzles);
        self::assertCount(1, $crawler->filter('[data-league-wizard-puzzle-group]'));
        $this->post($puzzles, $this->fill($this->values($crawler, 'form[data-league-wizard-puzzles]'), [
            'groups' => [[
                'mode' => 'weekly',
                'weekly' => [
                    ['brand' => ManufacturerFixture::MANUFACTURER_TREFL, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
                    ['brand' => ManufacturerFixture::MANUFACTURER_TREFL, 'puzzle' => PuzzleFixture::PUZZLE_1000_02],
                    ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => 'Quiet Harbour at Dawn', 'piecesCount' => '500'],
                    ['brand' => '', 'puzzle' => ''],
                ],
            ]],
        ]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/teams');
        self::assertSame(
            [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_02, 'Quiet Harbour at Dawn', null],
            array_map(static fn (mixed $value): mixed => $value, $this->database->fetchFirstColumn(
                "SELECT CASE WHEN p.name = 'Quiet Harbour at Dawn' THEN p.name ELSE p.id::text END FROM league_week lw JOIN league_week_round lwr ON lwr.week_id = lw.id LEFT JOIN competition_round_puzzle crp ON crp.round_id = lwr.round_id LEFT JOIN puzzle p ON p.id = crp.puzzle_id WHERE lw.league_id = :id ORDER BY lw.position",
                ['id' => $leagueId],
            )),
        );
        self::assertSame(['total'], $this->database->fetchFirstColumn(
            'SELECT DISTINCT cr.puzzle_format FROM league_week lw JOIN league_week_round lwr ON lwr.week_id = lw.id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id',
            ['id' => $leagueId],
        ));

        // Going back to the first step keeps the league - the name changes, the category is fixed now
        $crawler = $this->browser->request('GET', '/en/league-wizard?league=' . $leagueId);
        self::assertResponseIsSuccessful();
        self::assertNotNull($crawler->filter('input[name$="[category]"]')->first()->attr('disabled'));
        $this->post('/en/league-wizard?league=' . $leagueId, $this->fill($this->values($crawler, 'form[data-league-wizard-basics]'), [
            'name' => 'Riverbend Thursday Solo Nights',
        ]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/places');
        self::assertSame('Riverbend Thursday Solo Nights', $this->database->fetchOne('SELECT name FROM league WHERE id = :id', ['id' => $leagueId]));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM league WHERE name LIKE 'Riverbend Thursday Solo%'"));
        self::assertSame(4, $this->number('SELECT COUNT(*) FROM league_week WHERE league_id = :id', ['id' => $leagueId]));
    }

    public function testAPointsLeague(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Cedar Hill Points League', RoundCategory::Duo);

        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));
        $this->post($this->placesUrl($leagueId), $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [['name' => 'Cedar Hill Hall', 'weekday' => '3', 'startTime' => '19:30']],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '3',
            'minutesLimit' => '75',
            'hasDivisions' => '0',
        ]));

        $scoring = '/en/league-wizard/' . $leagueId . '/scoring';
        $crawler = $this->browser->request('GET', $scoring);
        self::assertCount(1, $crawler->filter('[data-league-wizard-strategy="' . PointsTableScoring::KEY . '"]'));
        // Fewer than 4 nights: every night counts unless the organiser says otherwise
        self::assertSame('', (string) $crawler->filter('input[name$="[bestOf]"]')->attr('value'));
        $this->post($scoring, $this->fill($this->values($crawler, 'form[data-league-wizard-scoring]'), [
            'scoring' => PointsTableScoring::KEY,
            'bestOf' => '',
            'penaltySecondsPerPiece' => '0',
        ]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/puzzles');
        $rules = $this->rules($leagueId);
        self::assertSame(PointsTableScoring::KEY, $rules['scoring']['key']);
        self::assertNull($rules['count']['params']['n']);

        // The review explains the rules from the strategies themselves
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/review');
        self::assertResponseIsSuccessful();
        self::assertGreaterThanOrEqual(3, $crawler->filter('[data-league-wizard-rules] li')->count());
        $this->assertNoInternalWords($crawler);

        // Back on the step: the chosen way to score is shown as chosen
        $crawler = $this->browser->request('GET', $scoring);
        self::assertSame('checked', $crawler->filter('[data-league-wizard-strategy="' . PointsTableScoring::KEY . '"] input')->attr('checked'));
    }

    public function testContinueSettingUpFromTheEntry(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Willow Lane Draft League', RoundCategory::Solo);

        $crawler = $this->browser->request('GET', '/en/new-event');
        self::assertStringContainsString('Willow Lane Draft League', $crawler->filter('[data-event-wizard-leagues-to-continue]')->text());

        $this->browser->request('GET', '/en/league-wizard/' . $leagueId);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/places');
    }

    public function testAnonymousVisitorsAreSentToSignIn(): void
    {
        foreach (['/en/league-wizard', '/en/league-wizard/' . LeagueFixture::LEAGUE_RIVERBEND . '/places', '/en/league-wizard/' . LeagueFixture::LEAGUE_RIVERBEND . '/review'] as $url) {
            $this->browser->request('GET', $url);
            self::assertResponseRedirects();
            self::assertStringContainsString('login', (string) $this->browser->getResponse()->headers->get('Location'));
        }
    }

    public function testAnotherPlayerCannotOpenOrChangeALeague(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['places', 'scoring', 'puzzles', 'teams', 'review'] as $step) {
            $this->browser->request('GET', '/en/league-wizard/' . LeagueFixture::LEAGUE_RIVERBEND . '/' . $step);
            self::assertResponseStatusCodeSame(403, $step);
        }

        $this->browser->request('GET', '/en/league-wizard?league=' . LeagueFixture::LEAGUE_RIVERBEND);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('POST', '/en/league-wizard/' . LeagueFixture::LEAGUE_RIVERBEND . '/review', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('POST', '/en/league-wizard/' . LeagueFixture::LEAGUE_RIVERBEND . '/places', ['x' => 'y']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league_week WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testWrongAnswersAreRefusedBeforeAnythingIsWritten(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Birch Road League', RoundCategory::Team);
        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));
        $this->post($this->placesUrl($leagueId), $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [
                ['name' => 'Birch Hall', 'weekday' => '1', 'startTime' => '7pm'],
                ['name' => 'Birch Hall', 'weekday' => '2', 'startTime' => '19:00'],
            ],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '6',
            'minutesLimit' => '90',
            'hasDivisions' => '1',
            'divisions' => ['Competitive', ''],
            'sides' => '1',
        ]));
        self::assertResponseStatusCodeSame(422);
        $text = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Enter the start time as hours:minutes', $text);
        self::assertStringContainsString('This place is listed twice', $text);
        self::assertStringContainsString('Name at least two groups', $text);
        $this->assertNoInternalWords(new Crawler($text, 'http://localhost'));
        $this->assertShape($leagueId, events: 0, rounds: 0, weeks: 0);
    }

    private function startLeague(string $name, RoundCategory $category): string
    {
        $crawler = $this->browser->request('GET', '/en/league-wizard');
        $this->post('/en/league-wizard', $this->fill($this->values($crawler, 'form[data-league-wizard-basics]'), [
            'name' => $name,
            'category' => $category->value,
            'home' => 'new',
        ]));
        self::assertResponseStatusCodeSame(303);

        return $this->leagueId($name);
    }

    private function placesUrl(string $leagueId): string
    {
        return '/en/league-wizard/' . $leagueId . '/places';
    }

    private function leagueId(string $name): string
    {
        $id = $this->database->fetchOne('SELECT id::text FROM league WHERE name = :name', ['name' => $name]);
        self::assertIsString($id);

        return $id;
    }

    private function assertShape(string $leagueId, int $events, int $rounds, int $weeks): void
    {
        self::assertSame($weeks, $this->number('SELECT COUNT(*) FROM league_week WHERE league_id = :id', ['id' => $leagueId]));
        self::assertSame($rounds, $this->number('SELECT COUNT(*) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id', ['id' => $leagueId]));
        self::assertSame($events, $this->number(
            'SELECT COUNT(DISTINCT cr.competition_id) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id',
            ['id' => $leagueId],
        ));
        // Every round of those events belongs to the league - nothing left over from a second send
        self::assertSame($rounds, $this->number(
            'SELECT COUNT(*) FROM competition_round WHERE competition_id IN (SELECT cr.competition_id FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id)',
            ['id' => $leagueId],
        ));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function number(string $sql, array $parameters = []): int
    {
        return self::toInt($this->database->fetchOne($sql, $parameters));
    }

    private static function toInt(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function assertPool(string $leagueId, int $size): void
    {
        $rows = $this->database->fetchAllAssociative(
            'SELECT cr.puzzle_format, cr.puzzles_to_solve, (SELECT COUNT(*) FROM competition_round_puzzle crp WHERE crp.round_id = cr.id) AS puzzles
            FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id',
            ['id' => $leagueId],
        );
        self::assertCount(24, $rows);

        foreach ($rows as $row) {
            self::assertSame('pick', $row['puzzle_format']);
            self::assertSame(1, self::toInt($row['puzzles_to_solve']));
            self::assertSame($size, self::toInt($row['puzzles']));
        }
    }

    /**
     * @return array{scoring: array{key: string}, count: array{key: string, params: array<string, mixed>}, penaltySecondsPerPiece: int}
     */
    private function rules(string $leagueId): array
    {
        $json = $this->database->fetchOne('SELECT rules::text FROM league WHERE id = :id', ['id' => $leagueId]);
        self::assertIsString($json);
        $rules = json_decode($json, true);
        self::assertIsArray($rules);

        /** @var array{scoring: array{key: string}, count: array{key: string, params: array<string, mixed>}, penaltySecondsPerPiece: int} $rules */
        return $rules;
    }

    /**
     * @param list<array{string, string}> $puzzles
     *
     * @return list<array{brand: string, puzzle: string}>
     */
    private function pool(array $puzzles): array
    {
        return array_map(static fn (array $puzzle): array => ['brand' => $puzzle[0], 'puzzle' => $puzzle[1]], $puzzles);
    }

    /**
     * The form's values as PHP arrays (the CSRF token included) under its root name
     *
     * @return array{name: string, values: array<string, mixed>}
     */
    private function values(Crawler $crawler, string $selector): array
    {
        $form = $crawler->filter($selector)->form();
        $name = (string) $form->getFormNode()->getAttribute('name');

        /** @var array<string, mixed> $values */
        $values = $form->getPhpValues()[$name] ?? [];

        return ['name' => $name, 'values' => $values];
    }

    /**
     * @param array{name: string, values: array<string, mixed>} $form
     * @param array<string, mixed> $answers
     *
     * @return array{name: string, values: array<string, mixed>}
     */
    private function fill(array $form, array $answers): array
    {
        $form['values'] = array_replace($form['values'], $answers);

        return $form;
    }

    /**
     * @param array{name: string, values: array<string, mixed>} $form
     */
    private function post(string $url, array $form): void
    {
        $values = $form['values'];

        // Unticked boxes are not sent
        foreach ($values as $key => $value) {
            if ($value === '0' && in_array($key, ['awardsNight', 'sides'], true)) {
                unset($values[$key]);
            }
        }

        $this->browser->request('POST', $url, [$form['name'] => $values]);
    }

    private function assertNoInternalWords(Crawler $crawler): void
    {
        $text = mb_strtolower($crawler->filter('[data-league-wizard-page]')->text());

        foreach (self::INTERNAL_WORDS as $word) {
            self::assertDoesNotMatchRegularExpression('/\b' . $word . 's?\b/u', $text, sprintf('"%s" shown to the organiser', $word));
        }
    }
}
