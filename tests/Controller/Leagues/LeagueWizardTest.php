<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsFieldSizeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsTableScoring;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use SpeedPuzzling\Web\Tests\Controller\InternalApi\InternalApiRequests;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * The league path of the event wizard (docs/features/competitions-management/creation-wizard.md "A league"): the
 * "A league" card, the organiser's own shape end to end (2 places in 2 time zones on Monday and Tuesday competing as
 * sides = ONE event, 6 weeks, 2 groups, best 5 of 6 dropped at the end, 90 minutes + 10 s per piece, a pool of 6
 * puzzles), places that do not compete (an event each), a solo weekly league at one place of an organization, a points
 * league, time zones and clock changes, events of another organiser left alone, going back / sending again never
 * duplicates, and who may open it. Made-up names only.
 */
final class LeagueWizardTest extends WebTestCase
{
    use InternalApiRequests;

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
        self::assertSame('/en/league-wizard', $crawler->filter('#event-wizard-kind-league')->attr('href'));
        self::assertStringContainsString('results add up to one winner', $crawler->filter('#event-wizard-kind-league')->text());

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
        // "Who plays?" starts without an answer, so its heading has the star; "Where does it belong?" starts with one
        self::assertCount(1, $crawler->filter('#league-wizard-category > .field-star'));
        self::assertCount(0, $crawler->filter('#league-wizard-home > .field-star'));
        // The cards with an icon stay one question of three radios, for the keyboard and a screen reader
        self::assertCount(3, $crawler->filter('[role="radiogroup"][aria-labelledby="league-wizard-category"].wz-choices--column label.wz-answer > input[type="radio"]'));
        self::assertCount(0, $crawler->filter('.wz-choices--refused'));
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
                ['name' => 'Harbour Hall', 'weekday' => '1', 'startTime' => '19:00', 'timezone' => 'America/Chicago', 'side' => 'North'],
                ['name' => 'Harbour Hall Annex', 'weekday' => '2', 'startTime' => '19:00', 'timezone' => 'America/Chicago', 'side' => 'North'],
                ['name' => 'Pine Street Library', 'weekday' => '2', 'startTime' => '18:30', 'timezone' => 'America/Denver', 'side' => 'South'],
            ],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '6',
            'minutesLimit' => '90',
            'awardsNight' => '1',
            'hasDivisions' => '1',
            'divisions' => ['Competitive', 'Development'],
            'sides' => '1',
        ]);
        // First a preview of every place's nights, nothing written yet
        $crawler = $this->showNights($places, $form);
        self::assertResponseIsSuccessful();
        $this->assertNoInternalWords($crawler);
        self::assertCount(1, $crawler->filter('[data-league-wizard-preview-event]'));
        self::assertCount(3, $crawler->filter('[data-league-wizard-preview-place]'));
        // Places against each other: the text says all places share one event
        self::assertStringContainsString('All places share one event', $crawler->filter('[data-league-wizard-sides]')->text());
        // Both places of one side together, the awards night a week after the last night (a Tuesday)
        self::assertSame(['North', 'South'], $crawler->filter('[data-league-wizard-preview-side]')->extract(['data-league-wizard-preview-side']));
        self::assertCount(2, $crawler->filter('[data-league-wizard-preview-side="North"] [data-league-wizard-preview-place]'));
        self::assertStringContainsString('15 Dec 2026', $crawler->filter('[data-league-wizard-awards-night]')->text());
        self::assertStringContainsString('America/Denver', str_replace(' ', '_', $crawler->filter('[data-league-wizard-preview]')->text()));
        $this->assertShape($leagueId, events: 0, rounds: 0, weeks: 0);
        // An answer changed after the preview: the page's script shows this instead of the button
        self::assertCount(1, $crawler->filter('[data-league-wizard-stale][hidden] button[form="league-wizard-places"]'));
        self::assertCount(1, $crawler->filter('form#league-wizard-places'));
        $this->browser->submit($crawler->filter('form[data-league-wizard-create-nights]')->form());
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');

        // Places against each other (J16): ONE event holding every place's nights, a night per place per group per week
        // and the awards night as a last week of its own
        $this->assertShape($leagueId, events: 1, rounds: 36, weeks: 7);
        self::assertSame(['Competitive', 'Development'], $this->database->fetchFirstColumn('SELECT name FROM league_division WHERE league_id = :id ORDER BY position', ['id' => $leagueId]));
        self::assertSame(['North', 'South'], $this->database->fetchFirstColumn('SELECT name FROM league_group WHERE league_id = :id ORDER BY position', ['id' => $leagueId]));
        self::assertSame([90], array_map(self::toInt(...), $this->database->fetchFirstColumn(
            'SELECT DISTINCT cr.minutes_limit FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id',
            ['id' => $leagueId],
        )));
        // Every week: all three places, both groups; Monday and Tuesday nights of the same week
        self::assertSame([6], array_map(self::toInt(...), $this->database->fetchFirstColumn(
            'SELECT DISTINCT COUNT(*) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id GROUP BY lw.id',
            ['id' => $leagueId],
        )));
        // One draft event of the new series, named as the league, with the awards night's week as its last days
        $events = $this->database->fetchAllAssociative(
            'SELECT name, is_draft, series_id::text AS series_id, date_from::date::text AS date_from, date_to::date::text AS date_to FROM competition WHERE series_id = :series ORDER BY date_from',
            ['series' => $seriesId],
        );
        self::assertSame([
            ['name' => 'Lakeside Puzzle League', 'is_draft' => true, 'series_id' => $seriesId, 'date_from' => '2026-11-02', 'date_to' => '2026-12-15'],
        ], $events);
        // Each night named by its place, starting at the place's own clock in the place's own zone (stored in UTC)
        self::assertSame([
            ['Week 1 - Harbour Hall - Competitive', 'America/Chicago', '2026-11-03 01:00'],
            ['Week 1 - Harbour Hall Annex - Competitive', 'America/Chicago', '2026-11-04 01:00'],
            ['Week 1 - Pine Street Library - Competitive', 'America/Denver', '2026-11-04 01:30'],
        ], array_map(static fn (array $row): array => array_values($row), $this->database->fetchAllAssociative(
            "SELECT cr.name, cr.timezone, to_char(cr.starts_at, 'YYYY-MM-DD HH24:MI') FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id
            JOIN league_division d ON d.id = lwr.league_division_id WHERE lw.league_id = :id AND lw.position = 1 AND d.name = 'Competitive' ORDER BY cr.starts_at, cr.name",
            ['id' => $leagueId],
        )));
        // After the clocks go back (1 Nov): week 2 at 19:00 local is still 01:00 UTC in Chicago (CST), the zone stays
        self::assertSame('2026-11-10 01:00', $this->database->fetchOne(
            "SELECT to_char(cr.starts_at, 'YYYY-MM-DD HH24:MI') FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id AND lw.position = 2 AND cr.name = 'Week 2 - Harbour Hall - Competitive'",
            ['id' => $leagueId],
        ));

        // Every night knows its place and the place's side (ROSTER enters a team only into its own place's nights)
        $placesAndSides = "SELECT lwr.place, g.name, COUNT(*) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id LEFT JOIN league_group g ON g.id = lwr.league_group_id
            WHERE lw.league_id = :id GROUP BY lwr.place, g.name ORDER BY lwr.place";
        $expectedPlaces = [['Harbour Hall', 'North', 12], ['Harbour Hall Annex', 'North', 12], ['Pine Street Library', 'South', 12]];
        self::assertSame($expectedPlaces, array_map(static fn (array $row): array => [$row['place'], $row['name'], self::toInt($row['count'])], $this->database->fetchAllAssociative($placesAndSides, ['id' => $leagueId])));

        // The weeks page shows them and keeps them on a save that does not touch them, and changes them when asked
        $crawler = $this->browser->request('GET', '/en/manage-league/' . $leagueId . '/weeks');
        self::assertResponseIsSuccessful();
        self::assertSame('Harbour Hall', $crawler->filter('[data-league-week-round-place] option[selected]')->first()->attr('value'));
        $weeksForm = $crawler->filter('form[data-league-weeks-form]')->form();
        $this->browser->submit($weeksForm);
        self::assertResponseRedirects('/en/manage-league/' . $leagueId . '/weeks');
        self::assertSame($expectedPlaces, array_map(static fn (array $row): array => [$row['place'], $row['name'], self::toInt($row['count'])], $this->database->fetchAllAssociative($placesAndSides, ['id' => $leagueId])));

        // A place renamed under "Places" is renamed for every night of it at once, a night's side changes on its own
        $crawler = $this->browser->request('GET', '/en/manage-league/' . $leagueId . '/weeks');
        $weeksForm = $crawler->filter('form[data-league-weeks-form]')->form();
        $renameField = (string) $crawler->filter('[data-league-week-place-rename="Harbour Hall"]')->attr('name');
        $sideField = (string) $crawler->filter('[data-league-week-round-side]')->first()->attr('name');
        $southId = $this->database->fetchOne("SELECT id::text FROM league_group WHERE league_id = :id AND name = 'South'", ['id' => $leagueId]);
        self::assertIsString($southId);
        $weeksForm[$renameField] = '  Harbour   Hall Upstairs ';
        $weeksForm[$sideField] = $southId;
        $this->browser->submit($weeksForm);
        self::assertResponseRedirects('/en/manage-league/' . $leagueId . '/weeks');
        self::assertSame(12, $this->number("SELECT COUNT(*) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id AND lwr.place = 'Harbour Hall Upstairs'", ['id' => $leagueId]));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id AND lwr.place = 'Harbour Hall'", ['id' => $leagueId]));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN league_group g ON g.id = lwr.league_group_id WHERE lw.league_id = :id AND lwr.place = 'Harbour Hall Upstairs' AND g.name = 'South'", ['id' => $leagueId]));
        // ...and in its nights' titles: only the segment that is exactly the old name ("Week 1 - Harbour Hall - Competitive")
        $titles = $this->database->fetchFirstColumn("SELECT cr.name FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id AND lwr.place = 'Harbour Hall Upstairs' ORDER BY cr.name", ['id' => $leagueId]);
        self::assertCount(12, $titles);
        self::assertSame([], array_values(array_filter($titles, static fn (mixed $title): bool => !is_string($title) || !str_contains($title, ' - Harbour Hall Upstairs'))));

        // Refused (422, nothing saved): a place with `|` or over 80 characters, a side of another league
        $crawler = $this->browser->request('GET', '/en/manage-league/' . $leagueId . '/weeks');
        $renameField = (string) $crawler->filter('[data-league-week-place-rename="Harbour Hall Upstairs"]')->attr('name');

        foreach ([[$renameField, 'Harbour | Upstairs'], [$renameField, str_repeat('h', 81)], [$sideField, LeagueFixture::LEAGUE_GROUP_NORTH]] as [$field, $value]) {
            $weeksForm = $crawler->filter('form[data-league-weeks-form]')->form();
            $weeksForm->disableValidation();
            $weeksForm[$field] = $value;
            $this->browser->submit($weeksForm);
            self::assertResponseStatusCodeSame(422, $value);
        }

        self::assertSame(12, $this->number("SELECT COUNT(*) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id AND lwr.place = 'Harbour Hall Upstairs'", ['id' => $leagueId]));

        // A regular night left without a place in an event whose other nights have one is a warning on the organiser page
        $crawler = $this->browser->request('GET', '/en/manage-league/' . $leagueId);
        self::assertCount(0, $crawler->filter('[data-league-night-without-place]'));
        $this->database->executeStatement("UPDATE league_week_round SET place = NULL WHERE id = (SELECT lwr.id FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id AND lwr.place = 'Pine Street Library' AND lwr.make_up = false ORDER BY lw.position LIMIT 1)", ['id' => $leagueId]);
        $crawler = $this->browser->request('GET', '/en/manage-league/' . $leagueId);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-league-night-without-place]'));
        $this->database->executeStatement("UPDATE league_week_round lwr SET place = 'Pine Street Library' FROM league_week lw WHERE lw.id = lwr.week_id AND lw.league_id = :id AND lwr.place IS NULL", ['id' => $leagueId]);

        // Sending the nights again (another tab, the back button) creates nothing and goes on
        $this->post($places, $form);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');
        $this->assertShape($leagueId, events: 1, rounds: 36, weeks: 7);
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

        // Two groups: a way to score by points asks whose place brings them (a times league stores nothing of it)
        self::assertSame(['same', 'whole'], $crawler->filter('[data-league-wizard-division-points] input')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        self::assertArrayNotHasKey('pointsFrom', $rules);
        $answers = $this->fill($this->values($crawler, 'form[data-league-wizard-scoring]'), ['bestOf' => '5', 'divisionPoints' => 'whole', 'penaltySecondsPerPiece' => '10']);
        $this->post($scoring, $this->fill($answers, ['scoring' => PointsTableScoring::KEY]));
        self::assertSame('whole_round', $this->rules($leagueId)['pointsFrom'] ?? null);
        self::assertSame('whole', $this->browser->request('GET', $scoring)->filter('[data-league-wizard-division-points] input:checked')->attr('value'));
        $this->post($scoring, $answers);
        self::assertArrayNotHasKey('pointsFrom', $this->rules($leagueId));

        // Lists of each division's own (typed on the settings page) can stay; another way to score by place, with "own"
        // still ticked, saves and drops them as the settings page does - never a refusal
        $this->database->executeStatement(
            "UPDATE league SET rules = rules || jsonb_build_object('scoring', CAST('{\"key\": \"points_table\", \"params\": {\"table\": [5, 3]}}' AS jsonb), 'divisionScoring', (SELECT jsonb_object_agg(id, CAST('{\"table\": [9, 7]}' AS jsonb)) FROM league_division WHERE league_id = :id)) WHERE id = :id",
            ['id' => $leagueId],
        );
        $own = $this->browser->request('GET', $scoring);
        self::assertSame(['same', 'own', 'whole'], $own->filter('[data-league-wizard-division-points] input')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        $ownAnswers = $this->values($own, 'form[data-league-wizard-scoring]');
        $this->post($scoring, $ownAnswers);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/puzzles');
        self::assertCount(2, $this->rules($leagueId)['divisionScoring'] ?? []);
        $this->post($scoring, $this->fill($ownAnswers, ['scoring' => PointsFieldSizeScoring::KEY]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/puzzles');
        self::assertSame(PointsFieldSizeScoring::KEY, $this->rules($leagueId)['scoring']['key']);
        self::assertArrayNotHasKey('divisionScoring', $this->rules($leagueId));
        $this->post($scoring, $answers);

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
        self::assertSame(
            '/en/manage-league/' . $leagueId . '/roster',
            $crawler->filter('[data-league-wizard-roster]')->attr('href'),
        );

        // Both pages lead back to the last step while the league is not published
        foreach (['roster', 'teams'] as $leaguePage) {
            $back = $this->browser->request('GET', '/en/manage-league/' . $leagueId . '/' . $leaguePage)->filter('[data-league-wizard-back]');
            self::assertSame('Back to setting up: Check and publish', $back->text());
            self::assertSame('/en/league-wizard/' . $leagueId . '/review', $back->attr('href'));
        }

        // 6. Check and publish - the series, the event and the league at once
        $review = '/en/league-wizard/' . $leagueId . '/review';
        $crawler = $this->browser->request('GET', $review);
        self::assertResponseIsSuccessful();
        $this->assertNoInternalWords($crawler);
        // Counted as the nights below are: each group plays on all 18, never "36 nights" (its rounds)
        self::assertSame(
            ['Competitive Puzzles set for 18 of 18 nights', 'Development Puzzles set for 18 of 18 nights'],
            $crawler->filter('[data-league-wizard-puzzle-nights] li')->each(static fn (Crawler $line): string => $line->text()),
        );
        // A night = a day at a place: two places on the same Tuesday are two nights, the two groups of one evening one
        // (3 places × 6 weeks)
        self::assertStringContainsString('18 nights', $crawler->filter('[data-league-wizard-nights]')->text());
        // 5 of 6 nights count, 10 seconds per missing piece, two sides: every rule chosen is said
        self::assertSame([
            'Lowest total time wins',
            // With the season's total, and who missed a week named by the league's category
            'The best 5 of 6 weeks count - the others are dropped at the end of the season',
            'Missed weeks are dropped before played ones',
            'During the season, a team that missed a week is not ranked yet. At the end, 5 weeks played are enough to be ranked',
            'Each side counts as many best teams as the smaller side has',
            'Not finished in time: the time limit plus 10 seconds for each missing piece',
        ], $crawler->filter('[data-league-wizard-rules] li')->each(static fn (Crawler $line): string => trim($line->text())));
        $this->browser->submit($crawler->filter('form[data-league-wizard-publish]')->form());
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/done', 303);
        self::assertTrue((bool) $this->database->fetchOne('SELECT published_at IS NOT NULL FROM league WHERE id = :id', ['id' => $leagueId]));
        self::assertFalse((bool) $this->database->fetchOne('SELECT is_draft FROM competition_series WHERE id = :id', ['id' => $seriesId]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition WHERE series_id = :id AND is_draft', ['id' => $seriesId]));

        // Published from another tab again: nothing sent twice, on to the league
        $this->browser->request('POST', $review, ['_token' => $crawler->filter('form[data-league-wizard-publish] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/done', 303);

        // "All set": the teams are what is missing (the puzzles are set)
        $crawler = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertNoInternalWords($crawler);
        self::assertSame('teams', $crawler->filter('[data-wizard-done-thing]')->first()->attr('data-wizard-done-thing'));
        self::assertCount(0, $crawler->filter('[data-wizard-done-thing="puzzles"]'));
    }

    public function testPlacesThatDoNotCompeteGetAnEventEach(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Elm Park League', RoundCategory::Team);
        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));
        // Nobody is asked for a side before the organiser says that places compete
        self::assertSame('0', $crawler->filter('[data-league-wizard-sides] input[checked]')->attr('value'));
        self::assertNotNull($crawler->filter('[data-league-wizard-place] [data-show-field="sides"]')->first()->attr('hidden'));
        $this->createNights($this->placesUrl($leagueId), $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [
                ['name' => 'Elm Park Hall', 'weekday' => '1', 'startTime' => '19:00', 'timezone' => 'Europe/London'],
                ['name' => 'Elm Park Cafe', 'weekday' => '3', 'startTime' => '19:00', 'timezone' => 'Europe/London'],
            ],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '2',
            'minutesLimit' => '60',
            'hasDivisions' => '0',
        ]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');

        // J5: an event per place, each holding its own nights
        $this->assertShape($leagueId, events: 2, rounds: 4, weeks: 2);
        self::assertSame(['Elm Park League - Elm Park Cafe', 'Elm Park League - Elm Park Hall'], $this->database->fetchFirstColumn(
            'SELECT DISTINCT c.name FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id JOIN competition c ON c.id = cr.competition_id WHERE lw.league_id = :id ORDER BY c.name',
            ['id' => $leagueId],
        ));
        self::assertSame(['Week 1', 'Week 2'], $this->database->fetchFirstColumn(
            'SELECT DISTINCT cr.name FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id ORDER BY cr.name',
            ['id' => $leagueId],
        ));

        // "How many of the 2 nights count?" says which they are - the places play on two weekdays, so by their weeks
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/scoring');
        // (each date kept on one line: a no-break space in it)
        self::assertSame("Your 2 nights are in the weeks of 2\u{a0}Nov, 9\u{a0}Nov", $crawler->filter('[data-league-wizard-counting-nights]')->text());
        $crawler = $this->browser->request('GET', '/en/manage-league/' . $leagueId . '/settings');
        // The settings say it in the wizard's sentence
        self::assertStringContainsString("Your 2 nights are in the weeks of 2\u{a0}Nov, 9\u{a0}Nov", $crawler->filter('#rule-count')->text());

        // Each place's event says it is one place of the league; a third place at another organiser's event is counted,
        // never named (EventLeaguePlacesNotes)
        $hall = $this->eventId('Elm Park League - Elm Park Hall');
        $cafe = $this->eventId('Elm Park League - Elm Park Cafe');
        $otherEvent = Uuid::uuid7()->toString();
        $otherRound = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            "INSERT INTO competition (id, name, location, location_country_code, date_from, date_to, is_online, is_draft, approved_at, created_at)
             VALUES (:id, 'Hidden Cove Night', 'Hidden Cove', 'gb', '2026-11-04', '2026-11-04', false, true, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $otherEvent],
        );
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, category, slug) VALUES (:id, :event, 'Hidden Cove Night', 60, '2026-11-04 19:00', 'team', 'hidden-cove-night')",
            ['id' => $otherRound, 'event' => $otherEvent],
        );
        $this->database->executeStatement(
            "INSERT INTO league_week_round (id, week_id, round_id, league_division_id, make_up, place) SELECT gen_uuid_v7(), lw.id, :round, NULL, false, 'Hidden Cove' FROM league_week lw WHERE lw.league_id = :league AND lw.position = 1",
            ['round' => $otherRound, 'league' => $leagueId],
        );

        foreach (['/en/manage-event/', '/en/edit-event/'] as $page) {
            $crawler = $this->browser->request('GET', $page . $hall);
            self::assertResponseIsSuccessful();
            $note = $crawler->filter('[data-event-league-places]');
            self::assertCount(1, $note, $page);
            self::assertStringContainsString('These are the Elm Park Hall nights of Elm Park League.', $note->text());
            self::assertSame(['Elm Park Cafe' => '/en/manage-event/' . $cafe], array_column($note->filter('[data-event-league-places-others] a')->each(static fn (Crawler $link): array => [$link->text(), (string) $link->attr('href')]), 1, 0));
            self::assertStringContainsString('Elm Park Cafe · 1 more place you don\'t manage', $note->filter('[data-event-league-places-others]')->text());
            self::assertStringContainsString('The location, registration link and logo here are for Elm Park Hall only.', $note->text());
            self::assertSame('/en/manage-league/' . $leagueId, $note->filter('[data-event-league-places-league]')->attr('href'));
            // The Overview's notice leads to the table too, so the league gets no rows of its own there
            self::assertSame($page === '/en/manage-event/' ? ['/en/manage-league/' . $leagueId . '#table-now'] : [], $note->filter('[data-event-league-table-link]')->each(static fn (Crawler $link): null|string => $link->attr('href')));
            self::assertCount(0, $crawler->filter('[data-event-leagues]'));
            self::assertStringNotContainsString('Hidden Cove', (string) $this->browser->getResponse()->getContent());
        }

        // The Details form says it again under the fields that are this place's alone
        self::assertSame(
            ['For Elm Park Hall only', 'For Elm Park Hall only', 'For Elm Park Hall only'],
            $crawler->filter('[data-event-league-place-only]')->each(static fn (Crawler $line): string => $line->text()),
        );
        self::assertCount(1, $crawler->filter('#event-basics [data-event-league-place-only]'), 'the logo');
        self::assertCount(1, $crawler->filter('#event-links [data-event-league-place-only]'), 'the registration link');

        // Only places the viewer does not manage left: said in one sentence, nobody named
        $this->database->executeStatement(
            'DELETE FROM league_week_round WHERE round_id IN (SELECT id FROM competition_round WHERE competition_id = :event)',
            ['event' => $cafe],
        );
        $note = $this->browser->request('GET', '/en/manage-event/' . $hall)->filter('[data-event-league-places-others]');
        self::assertSame("The league's other place is an event you don't manage.", $note->text());
        self::assertCount(0, $note->filter('a'));
    }

    /**
     * Towns that do not compete, each with a ranking of its own, and every group on one results list (side-tables.md):
     * one round a night whose event has the groups as divisions - not a round for each group.
     */
    public function testTownsRankedApartWithTheGroupsOnOneResultsList(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Two Towns League', RoundCategory::Team);
        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));
        // Both are off until the organiser asks for them
        self::assertCount(0, $crawler->filter('[data-league-wizard-ranked-apart] input[checked], [data-league-wizard-share-round] input[checked]'));
        $answers = $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [
                ['name' => 'Harbour Hall', 'weekday' => '1', 'startTime' => '19:00', 'timezone' => 'Europe/London'],
                ['name' => 'Old Mill', 'weekday' => '3', 'startTime' => '19:00', 'timezone' => 'Europe/London'],
            ],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '3',
            'minutesLimit' => '60',
            'hasDivisions' => '1',
            'divisions' => ['Gold', 'Silver', 'Bronze'],
        ]);
        // A list for each group first - the page says how many that makes
        self::assertStringContainsString('18 results lists in all: each night one for every group', $this->showNights($this->placesUrl($leagueId), $answers)->filter('[data-league-wizard-preview-rounds]')->text());

        $answers = $this->fill($answers, ['placesRankedApart' => '1', 'groupsShareRound' => '1']);
        $crawler = $this->showNights($this->placesUrl($leagueId), $answers);
        self::assertStringContainsString('One results list a night for all groups (Gold, Silver, Bronze) - 6 in all', $crawler->filter('[data-league-wizard-preview-rounds]')->text());
        self::assertCount(1, $crawler->filter('[data-league-wizard-preview-apart]'));
        $this->createNights($this->placesUrl($leagueId), $answers);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');

        // Two events of 3 rounds, every round in each of the league's three divisions
        self::assertSame(18, $this->number('SELECT COUNT(*) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id', ['id' => $leagueId]));
        self::assertSame(2, $this->number('SELECT COUNT(DISTINCT cr.competition_id) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id', ['id' => $leagueId]));
        self::assertSame(6, $this->number('SELECT COUNT(DISTINCT lwr.round_id) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id', ['id' => $leagueId]));
        self::assertSame(18, $this->number('SELECT COUNT(*) FROM competition_round_division crd WHERE crd.round_id IN (SELECT lwr.round_id FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id)', ['id' => $leagueId]));
        // The events' divisions are the league's, by themselves
        self::assertSame(6, $this->number('SELECT COUNT(*) FROM league_division_event_division m JOIN league_division ld ON ld.id = m.league_division_id JOIN competition_division cd ON cd.id = m.competition_division_id WHERE ld.league_id = :id AND ld.name = cd.name', ['id' => $leagueId]));
        self::assertSame(['event', 'own'], $this->divisionsAndSides($leagueId));
        self::assertSame(['Harbour Hall', 'Old Mill'], $this->database->fetchFirstColumn('SELECT name FROM league_group WHERE league_id = :id ORDER BY position', ['id' => $leagueId]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id LEFT JOIN league_group lg ON lg.id = lwr.league_group_id WHERE lw.league_id = :id AND lg.name IS DISTINCT FROM lwr.place', ['id' => $leagueId]));

        // The scoring step keeps both, and the puzzles are asked once for all groups
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/scoring');
        $this->browser->submit($crawler->filter('form[name="league_wizard_scoring_form"]')->form());
        self::assertResponseRedirects();
        self::assertSame(['event', 'own'], $this->divisionsAndSides($leagueId));
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/puzzles');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Silver', $crawler->filter('form[name="league_wizard_puzzles_form"]')->text());

        // Groups that share only some of their evenings are asked for one by one, as ever
        self::getContainer()->get(Connection::class)->executeStatement(
            "DELETE FROM league_week_round WHERE id = (SELECT lwr.id FROM league_week_round lwr JOIN league_week w ON w.id = lwr.week_id JOIN league_division d ON d.id = lwr.league_division_id WHERE w.league_id = :league AND w.position = 1 AND d.name = 'Silver' LIMIT 1)",
            ['league' => $leagueId],
        );
        self::assertStringContainsString('Silver', $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/puzzles')->filter('form[name="league_wizard_puzzles_form"]')->text());
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/review');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Each side is ranked on its own', $crawler->filter('[data-league-wizard-page]')->text());
        self::assertSame('none', $this->database->fetchOne("SELECT rules #>> '{sides,key}' FROM league WHERE id = :id", ['id' => $leagueId]), 'no place against another - nobody asked for it');
        $this->browser->request('GET', '/en/manage-league/' . $leagueId . '/weeks');
        self::assertResponseIsSuccessful();
    }

    public function testACountryWithSeveralTimeZonesAsksForThePlacesZone(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Prairie Wind League', RoundCategory::Team);
        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));
        $form = $this->values($crawler, 'form[data-league-wizard-places]');
        $unitedStates = $crawler->filter('select[name$="[country]"] option')->reduce(static fn (Crawler $option): bool => str_starts_with(trim($option->text()), 'United States'))->first()->attr('value');
        self::assertNotNull($unitedStates);

        $this->showNights($this->placesUrl($leagueId), $this->fill($form, [
            'country' => $unitedStates,
            'places' => [['name' => 'Prairie Hall', 'weekday' => '1', 'startTime' => '19:00', 'timezone' => '']],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '2',
            'minutesLimit' => '60',
            'hasDivisions' => '0',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Pick the time zone of this place', (string) $this->browser->getResponse()->getContent());
        $this->assertShape($leagueId, events: 0, rounds: 0, weeks: 0);

        // A zone filled in for the country before (Europe/Prague) is no answer for the United States: the country's own
        // default is filled in, shown with a note before anything is made of it
        $this->showNights($this->placesUrl($leagueId), $this->fill($form, [
            'country' => $unitedStates,
            'places' => [['name' => 'Prairie Hall', 'weekday' => '1', 'startTime' => '19:00', 'timezone' => 'Europe/Prague']],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '2',
            'minutesLimit' => '60',
            'hasDivisions' => '0',
        ]));
        self::assertResponseStatusCodeSame(422);
        $page = $this->browser->getCrawler();
        $zones = $page->filter('select[name$="[timezone]"]')->first();
        self::assertSame('America/New_York', $zones->filter('option[selected]')->attr('value'));
        self::assertStringContainsString('Check the time zone', $page->filter('[data-league-wizard-place]')->first()->text());
        self::assertContains($zones->filter('option')->eq(1)->attr('value'), \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, 'US'), 'The United States zones come first');
        $this->assertShape($leagueId, events: 0, rounds: 0, weeks: 0);
    }

    public function testEveryMissingAnswerOfThePlacesIsMarkedAtItsField(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Cedar Hill League', RoundCategory::Team);
        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));
        // Our own words at the fields, never the browser's bubble; the zone comes from the league's country
        self::assertNotNull($crawler->filter('form[data-league-wizard-places]')->attr('novalidate'));
        self::assertSame('Europe/London', $crawler->filter('select[name$="[timezone]"] option[selected]')->first()->attr('value'));
        $values = $this->values($crawler, 'form[data-league-wizard-places]');

        // Nothing filled in, and a second place left empty: the first one is asked for, the empty one is none
        $this->showNights($this->placesUrl($leagueId), $this->fill($values, ['places' => [
            ['name' => '', 'weekday' => '', 'startTime' => '', 'timezone' => 'Europe/Prague'],
            ['name' => '', 'weekday' => '', 'startTime' => '', 'timezone' => 'Europe/Prague'],
        ], 'firstNight' => '', 'weeks' => '', 'minutesLimit' => '', 'hasDivisions' => '0']));
        self::assertResponseStatusCodeSame(422);
        $page = $this->browser->getCrawler();
        $places = $page->filter('form[data-league-wizard-places] [data-league-wizard-place]');
        self::assertStringContainsString('Fill in the place.', $places->first()->text());
        self::assertStringContainsString('Pick the day you play there.', $places->first()->text());
        self::assertStringContainsString('Enter the start time', $places->first()->text());
        foreach (['Choose the first week.', 'Enter how many weeks you puzzle.', 'Enter how many minutes people have.'] as $error) {
            self::assertStringContainsString($error, $page->filter('form[data-league-wizard-places]')->text());
        }
        self::assertSame(1, substr_count($page->filter('form[data-league-wizard-places]')->text(), 'Fill in the place.'));
        // The two rows of "separate groups" are there again, empty ones are not sent back by the form
        self::assertSame(['', ''], $page->filter('[data-optional-rows-target="rows"] .wz-division input')->extract(['value']));
        self::assertSame(['places[divisions][0]', 'places[divisions][1]'], $page->filter('[data-optional-rows-target="rows"] .wz-division input')->extract(['name']));
        $this->assertShape($leagueId, events: 0, rounds: 0, weeks: 0);
    }

    public function testAStartTimeTheClocksSkipIsAskedAgain(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Night Owl League', RoundCategory::Solo);
        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));

        // 02:30 on Sunday 14 March 2027 does not exist in Chicago - a clear answer, never a 500
        $this->showNights($this->placesUrl($leagueId), $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [['name' => 'Night Owl Cafe', 'weekday' => '7', 'startTime' => '02:30', 'timezone' => 'America/Chicago']],
            'firstNight' => '2027-03-08',
            'weeks' => '2',
            'minutesLimit' => '60',
            'hasDivisions' => '0',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('the clocks change at this time here', (string) $this->browser->getResponse()->getContent());
        $this->assertShape($leagueId, events: 0, rounds: 0, weeks: 0);
    }

    public function testEventsOfAnotherOrganiserAreLeftAsTheyAre(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Maple Court League', RoundCategory::Team);
        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));
        $this->createNights($this->placesUrl($leagueId), $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [['name' => 'Maple Court', 'weekday' => '1', 'startTime' => '19:00', 'timezone' => 'Europe/London']],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '2',
            'minutesLimit' => '60',
            'hasDivisions' => '0',
        ]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');

        // Somebody else's draft event, its night (with a puzzle) linked into week 1 - this organiser may not edit it
        $otherEvent = Uuid::uuid7()->toString();
        $otherRound = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            "INSERT INTO competition (id, name, location, location_country_code, date_from, date_to, is_online, is_draft, approved_at, created_at)
             VALUES (:id, 'Hidden Cove Night', 'Hidden Cove', 'gb', '2026-11-04', '2026-11-04', false, true, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $otherEvent],
        );
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, category, slug) VALUES (:id, :event, 'Hidden Cove Night', 60, '2026-11-04 19:00', 'team', 'hidden-cove-night')",
            ['id' => $otherRound, 'event' => $otherEvent],
        );
        $this->database->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, false, :mode, false)',
            ['id' => Uuid::uuid7()->toString(), 'round' => $otherRound, 'puzzle' => PuzzleFixture::PUZZLE_500_03, 'mode' => 'automatic'],
        );
        $this->database->executeStatement(
            'INSERT INTO league_week_round (id, week_id, round_id, league_division_id, make_up) SELECT gen_uuid_v7(), lw.id, :round, NULL, false FROM league_week lw WHERE lw.league_id = :league AND lw.position = 1',
            ['round' => $otherRound, 'league' => $leagueId],
        );
        $puzzleName = $this->database->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_500_03]);
        self::assertIsString($puzzleName);

        // The puzzles step offers only this organiser's own nights and says who manages the other one - unnamed (a draft)
        $puzzles = '/en/league-wizard/' . $leagueId . '/puzzles';
        $crawler = $this->browser->request('GET', $puzzles);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('A draft event of another organiser is managed by someone else', $crawler->filter('[data-league-wizard-managed-elsewhere]')->text());
        self::assertStringNotContainsString('Hidden Cove', (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString($puzzleName, (string) $this->browser->getResponse()->getContent());
        $this->post($puzzles, $this->fill($this->values($crawler, 'form[data-league-wizard-puzzles]'), [
            'groups' => [['mode' => 'weekly', 'weekly' => [
                ['brand' => ManufacturerFixture::MANUFACTURER_TREFL, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
                ['brand' => ManufacturerFixture::MANUFACTURER_TREFL, 'puzzle' => PuzzleFixture::PUZZLE_1000_02],
            ]]],
        ]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/teams');
        // Its puzzle and format untouched
        self::assertSame([PuzzleFixture::PUZZLE_500_03], $this->database->fetchFirstColumn('SELECT puzzle_id::text FROM competition_round_puzzle WHERE round_id = :id', ['id' => $otherRound]));

        // Publishing publishes the organiser's own event only
        $review = '/en/league-wizard/' . $leagueId . '/review';
        $crawler = $this->browser->request('GET', $review);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Hidden Cove', (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString($puzzleName, (string) $this->browser->getResponse()->getContent());
        $this->browser->submit($crawler->filter('form[data-league-wizard-publish]')->form());
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/done', 303);
        self::assertTrue((bool) $this->database->fetchOne('SELECT is_draft FROM competition WHERE id = :id', ['id' => $otherEvent]));
        self::assertSame(0, $this->number(
            'SELECT COUNT(*) FROM competition c WHERE c.is_draft AND c.id IN (SELECT cr.competition_id FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id AND cr.id <> :other)',
            ['id' => $leagueId, 'other' => $otherRound],
        ));
    }

    /**
     * A season runs for months: the event the wizard makes of it, and a copy of that event (which is in no league), save
     * like every other - on the Details page, in the wizard and through the internal API. A wrong year is still refused
     */
    public function testTheEventOfALongSeasonCanBeSaved(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', '/en/league-wizard?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND);
        $this->post('/en/league-wizard?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, $this->fill($this->values($crawler, 'form[data-league-wizard-basics]'), [
            'name' => 'Riverbend Long Season',
            'category' => RoundCategory::Solo->value,
            'home' => 'organization:' . OrganizationFixture::ORGANIZATION_RIVERBEND,
        ]));
        $leagueId = $this->leagueId('Riverbend Long Season');
        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));
        $this->createNights($this->placesUrl($leagueId), $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [['name' => 'Riverside Community Room', 'weekday' => '4', 'startTime' => '18:00', 'timezone' => 'America/New_York']],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '40',
            'minutesLimit' => '60',
            'hasDivisions' => '0',
        ]));
        $eventId = $this->eventId('Riverbend Long Season');
        $dates = ['date_from' => '2026-11-05', 'date_to' => '2027-08-05'];
        self::assertSame($dates, $this->eventDates($eventId));

        // Details, saved with a small change; a last day a year later is a slip
        $details = '/en/edit-event/' . $eventId;
        $this->browser->request('GET', $details);
        $this->browser->submitForm('Save changes', ['competition_form[shortcut]' => 'RLS']);
        self::assertResponseRedirects($details);
        $this->browser->request('GET', $details);
        $this->browser->submitForm('Save changes', ['competition_form[dateTo]' => '05.08.2028']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The event cannot be longer than', (string) $this->browser->getResponse()->getContent());
        self::assertSame($dates, $this->eventDates($eventId));

        // The next season: every date moves along with the first day
        $copy = self::callInternalApi($this->browser, 'POST', '/internal-api/competitions/' . $eventId . '/duplicate', ['name' => 'Riverbend Next Season', 'dateFrom' => '2027-11-04']);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($copy['competitionId']);
        self::assertSame(['date_from' => '2027-11-04', 'date_to' => '2028-08-03'], $this->eventDates($copy['competitionId']));
        self::callInternalApi($this->browser, 'PATCH', '/internal-api/competitions/' . $copy['competitionId'], ['shortcut' => 'RNS']);
        self::assertResponseIsSuccessful();
        self::callInternalApi($this->browser, 'PATCH', '/internal-api/competitions/' . $copy['competitionId'], ['dateTo' => '2029-08-03']);
        self::assertResponseStatusCodeSame(400);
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
        $this->createNights($this->placesUrl($leagueId), $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [['name' => 'Riverside Community Room', 'weekday' => '4', 'startTime' => '18:00', 'timezone' => 'America/New_York']],
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '4',
            'minutesLimit' => '60',
            'hasDivisions' => '0',
        ]));
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');
        $this->assertShape($leagueId, events: 1, rounds: 4, weeks: 4);
        // The season starts on a Monday, the place plays on Thursdays: "How many of the 4 nights count?" names the nights
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/scoring');
        self::assertSame("Your 4 nights: 5\u{a0}Nov, 12\u{a0}Nov, 19\u{a0}Nov, 26\u{a0}Nov", $crawler->filter('[data-league-wizard-counting-nights]')->text());
        // The league's only event is the whole league - nothing to say on its page
        self::assertCount(0, $this->browser->request('GET', '/en/manage-event/' . $this->eventId('Riverbend Thursday Solo'))->filter('[data-event-league-places]'));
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
        // A solo league never speaks of teams
        $this->assertNoTeams($crawler);
        $weekly = $this->values($crawler, 'form[data-league-wizard-puzzles]');
        /** @var array{groups: array<int, array<string, mixed>>} $weeklyValues */
        $weeklyValues = $weekly['values'];
        $weeklyValues['groups'][0]['mode'] = 'weekly';
        $weeklyValues['groups'][0]['weekly'] = [
            ['brand' => ManufacturerFixture::MANUFACTURER_TREFL, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
            ['brand' => ManufacturerFixture::MANUFACTURER_TREFL, 'puzzle' => PuzzleFixture::PUZZLE_1000_02],
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => 'Quiet Harbour at Dawn', 'piecesCount' => '500'],
            ['brand' => '', 'puzzle' => ''],
        ];
        $weekly['values'] = $weeklyValues;
        $this->post($puzzles, $weekly);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/teams');
        // Sent again (the back button, a double click): the typed puzzle is the one made the first time
        $this->post($puzzles, $weekly);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/teams');
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM puzzle WHERE name = 'Quiet Harbour at Dawn'"));

        // (The ways to score explain themselves in the league rules' shared texts - not the wizard's)
        foreach (['teams', 'review'] as $step) {
            $this->assertNoTeams($this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/' . $step));
        }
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

        // The league's draft event is set up in the league wizard too
        $eventId = $this->database->fetchOne("SELECT id::text FROM competition WHERE name = 'Riverbend Thursday Solo' AND is_draft");
        self::assertIsString($eventId);
        $this->browser->request('GET', '/en/new-event/' . $eventId);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId);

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
        $this->createNights($this->placesUrl($leagueId), $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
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

        // More nights to count than the league has: refused on the server too
        $this->post($scoring, $this->fill($this->values($crawler, 'form[data-league-wizard-scoring]'), ['scoring' => PointsTableScoring::KEY, 'bestOf' => '9', 'penaltySecondsPerPiece' => '0']));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('At most 3', (string) $this->browser->getResponse()->getContent());
        self::assertSelectorCount(1, '[data-league-wizard-check]');

        $rules = $this->rules($leagueId);
        self::assertSame(PointsTableScoring::KEY, $rules['scoring']['key']);
        self::assertNull($rules['count']['params']['n']);

        // The review explains the rules from the strategies themselves
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/review');
        self::assertResponseIsSuccessful();
        self::assertGreaterThanOrEqual(3, $crawler->filter('[data-league-wizard-rules] li')->count());
        // A penalty left from a time scoring changes nothing in points - and nothing says it does
        $this->database->executeStatement("UPDATE league SET rules = jsonb_set(rules::jsonb, '{penaltySecondsPerPiece}', '10') WHERE id = :id", ['id' => $leagueId]);
        foreach (['/en/league-wizard/' . $leagueId . '/review' => '[data-league-wizard-rules]', '/en/manage-league/' . $leagueId . '/settings' => '[data-league-rules-together]'] as $url => $words) {
            $said = $this->browser->request('GET', $url)->filter($words)->text();
            self::assertStringContainsString('Not finished in time: after everyone who finished, in the order of pieces placed', $said);
            self::assertStringNotContainsString('time limit', $said);
        }
        $this->assertNoInternalWords($crawler);

        // Back on the step: the chosen way to score is shown as chosen
        $crawler = $this->browser->request('GET', $scoring);
        self::assertSame(PointsTableScoring::KEY, $crawler->filter('[data-league-wizard-strategy="' . PointsTableScoring::KEY . '"] input[checked]')->attr('value'));
    }

    /**
     * "Where does it belong?" of an organiser with many pages: the organizations first, then a page of its own, a few as
     * cards, the rest in a list - all one question, and two pages of one name are two answers.
     */
    public function testManyPagesStayOneQuestionAndTwoOfOneNameAreTwoAnswers(): void
    {
        $this->database->executeStatement(<<<SQL
INSERT INTO competition_series (id, name, slug, added_by_player_id, approved_at, created_at)
SELECT gen_uuid_v7(), CASE WHEN n <= 2 THEN 'Twin Mill Nights' ELSE 'Mill Nights ' || n END, 'mill-nights-' || n, :player, '2026-01-01', '2026-01-01'
FROM generate_series(1, 9) n
SQL, ['player' => self::ORGANISER]);
        $twins = $this->database->fetchFirstColumn("SELECT 'series:' || id::text FROM competition_series WHERE name = 'Twin Mill Nights' ORDER BY slug");
        self::assertCount(2, $twins);

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', '/en/league-wizard');
        self::assertResponseIsSuccessful();
        $homes = $crawler->filter('[data-league-wizard-home] input[name$="[home]"]')->each(static fn (Crawler $home): string => (string) $home->attr('value'));
        self::assertSame(['organization:' . OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT, 'organization:' . OrganizationFixture::ORGANIZATION_RIVERBEND], array_slice($homes, 0, 2));
        // A page of its own is another kind of answer: the last card, before "All other pages"
        self::assertSame('new', $crawler->filter('[data-league-wizard-home] .wz-choices input')->last()->attr('value'));
        self::assertSame($homes, array_unique($homes));

        foreach ($twins as $twin) {
            self::assertContains($twin, $homes);
        }

        self::assertLessThanOrEqual(6, $crawler->filter('[data-league-wizard-home] .wz-choices input')->count());
        self::assertNull($crawler->filter('[data-league-wizard-more-homes]')->attr('open'));

        // Refused for another reason: what was chosen in the list is seen
        $last = $homes[count($homes) - 1];
        self::assertCount(1, $crawler->filter('[data-league-wizard-more-homes] input[value="' . $last . '"]'));
        $form = $this->fill($this->values($crawler, 'form[data-league-wizard-basics]'), ['name' => '', 'category' => RoundCategory::Duo->value, 'home' => $last]);
        $this->post('/en/league-wizard', $form);
        self::assertResponseStatusCodeSame(422);
        $crawler = $this->browser->getCrawler();
        // Every step says first that it was refused
        self::assertCount(1, $crawler->filter('[data-league-wizard-check]'));
        self::assertCount(0, $crawler->filter('.wz-choices--refused'), 'Who plays was answered');
        self::assertNotNull($crawler->filter('[data-league-wizard-more-homes]')->attr('open'));
        self::assertSame($last, $crawler->filter('[data-league-wizard-home] input[checked]')->attr('value'));

        $this->post('/en/league-wizard', $this->fill($form, ['name' => 'Twin Mill League', 'home' => $twins[1]]));
        self::assertResponseStatusCodeSame(303);
        self::assertSame($twins[1], $this->database->fetchOne("SELECT 'series:' || series_id::text FROM league WHERE name = 'Twin Mill League'"));
    }

    /**
     * Who manages the league follows from where it belongs: the only organization of a player is chosen, a page of its
     * own stays a choice and says who manages it then - as the save makes it.
     */
    public function testTheOnlyOrganizationIsChosenAndTheQuestionSaysWhoManagesTheLeague(): void
    {
        $chosen = static fn (Crawler $page): null|string => $page->filter('[data-league-wizard-home] input[checked]')->attr('value');
        $managed = static fn (Crawler $page): string => $page->filter('[data-league-wizard-home] .mng-option:has(input[value="new"]) [data-league-wizard-managed]')->text();
        $riverbend = 'organization:' . OrganizationFixture::ORGANIZATION_RIVERBEND;

        $this->database->executeStatement('UPDATE organization SET added_by_player_id = NULL WHERE id = :id', ['id' => OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT]);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', '/en/league-wizard');
        self::assertSame($riverbend, $chosen($crawler));
        self::assertStringContainsString('Its organisers can manage the league too.', $crawler->filter('[data-league-wizard-home] .field-legend')->text());
        self::assertCount(1, $crawler->filter('[data-league-wizard-managed]'));
        self::assertSame('Only you manage it at first.', $managed($crawler));

        // A page of its own: a series outside the organization, exactly as the line says
        $this->post('/en/league-wizard', $this->fill($this->values($crawler, 'form[data-league-wizard-basics]'), ['name' => 'Lone Heron League', 'category' => RoundCategory::Solo->value, 'home' => 'new']));
        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM league l JOIN competition_series cs ON cs.id = l.series_id WHERE l.name = 'Lone Heron League' AND cs.organization_id IS NULL"));

        // Opened from the organization, a new page is made under it
        $url = '/en/league-wizard?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND;
        $crawler = $this->browser->request('GET', $url);
        self::assertStringEndsWith('can manage it too.', $managed($crawler));
        $this->post($url, $this->fill($this->values($crawler, 'form[data-league-wizard-basics]'), ['name' => 'Grey Heron League', 'category' => RoundCategory::Solo->value, 'home' => 'new']));
        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM league l JOIN competition_series cs ON cs.id = l.series_id WHERE l.name = 'Grey Heron League' AND cs.organization_id = '" . OrganizationFixture::ORGANIZATION_RIVERBEND . "'"));

        // Two organizations: none is the obvious one - and nobody without one is asked anything new
        $this->database->executeStatement('UPDATE organization SET added_by_player_id = :player WHERE id = :id', ['player' => self::ORGANISER, 'id' => OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT]);
        self::assertSame('new', $chosen($this->browser->request('GET', '/en/league-wizard')));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::assertSame('new', $chosen($this->browser->request('GET', '/en/league-wizard')));
    }

    public function testContinueSettingUpFromTheEntry(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Willow Lane Draft League', RoundCategory::Solo);

        $crawler = $this->browser->request('GET', '/en/new-event');
        self::assertStringContainsString('Willow Lane Draft League', $crawler->filter('[data-event-wizard-unfinished] [data-unfinished=league]')->text());

        $this->browser->request('GET', '/en/league-wizard/' . $leagueId);
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/places');

        // The last step opened before any night: what is missing and the way there - no rules of nothing, no Publish
        $review = '/en/league-wizard/' . $leagueId . '/review';
        $crawler = $this->browser->request('GET', $review);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('No nights yet', $crawler->filter('[data-league-wizard-review]')->text());
        self::assertCount(0, $crawler->filter('[data-league-wizard-rules], form[data-league-wizard-publish]'));
        self::assertSame('/en/league-wizard/' . $leagueId . '/places', $crawler->filter('a.btn-primary:not(.desk-button)')->attr('href'));

        // ... and from the league's own page while it is not published
        $crawler = $this->browser->request('GET', '/en/manage-league/' . $leagueId);
        self::assertResponseIsSuccessful();
        self::assertSame('/en/league-wizard/' . $leagueId, $crawler->filter('[data-league-wizard-continue]')->attr('href'));

        // "Continue setting up" of the league's draft series ("Manage events", its own page) goes on with the league - never
        // with the series' dates, whose nights would not be the league's
        $series = $this->database->fetchAssociative('SELECT cs.id::text AS id, cs.slug FROM competition_series cs JOIN league l ON l.series_id = cs.id WHERE l.id = :id', ['id' => $leagueId]);
        self::assertIsArray($series);
        self::assertIsString($series['id']);
        self::assertIsString($series['slug']);

        foreach (['/en/you-organize' => '[data-organized-id="' . $series['id'] . '"] [data-event-wizard-continue]', '/en/series/' . $series['slug'] => '[data-draft-banner] [data-event-wizard-continue]'] as $page => $link) {
            $href = (string) $this->browser->request('GET', $page)->filter($link)->attr('href');
            $this->browser->request('GET', $href);
            self::assertResponseRedirects('/en/league-wizard/' . $leagueId, message: $page);
        }

        foreach (['/dates', '/next-dates'] as $step) {
            $this->browser->request('GET', '/en/new-event/series/' . $series['id'] . $step);
            self::assertResponseRedirects('/en/league-wizard/' . $leagueId, message: $step);
        }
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

    /**
     * The league's logo is stored on its new series (docs/features/leagues/README.md "Logo")
     */
    public function testANewLeaguesLogoGoesOnItsSeries(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', '/en/league-wizard');
        self::assertCount(1, $crawler->filter('[data-league-wizard-logo] input[type=file]'));

        $form = $crawler->filter('form[data-league-wizard-basics]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $form[$name . '[name]'] = 'Willow Bend League';
        $form[$name . '[category]'] = RoundCategory::Solo->value;
        $home = $form[$name . '[home]'];
        self::assertInstanceOf(ChoiceFormField::class, $home);
        $home->select('new');
        $path = sys_get_temp_dir() . '/' . uniqid('league-logo-', true) . '.png';
        $image = imagecreatetruecolor(120, 120);
        assert($image !== false);
        imagepng($image, $path);
        $logo = $form[$name . '[logo]'];
        self::assertInstanceOf(FileFormField::class, $logo);
        $logo->upload($path);
        $this->browser->submit($form);
        @unlink($path);

        self::assertResponseStatusCodeSame(303);
        $seriesId = $this->database->fetchOne('SELECT series_id::text FROM league WHERE id = :id', ['id' => $this->leagueId('Willow Bend League')]);
        self::assertIsString($seriesId);
        $stored = $this->database->fetchOne('SELECT logo FROM competition_series WHERE id = :id', ['id' => $seriesId]);
        self::assertIsString($stored);
        self::assertStringStartsWith('competitions/' . $seriesId . '-', $stored);
    }

    /**
     * An existing series as the new league's home: the logo chosen becomes that series' logo
     */
    public function testALogoChosenForAnExistingSeriesReplacesItsLogo(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', '/en/league-wizard');
        $form = $crawler->filter('form[data-league-wizard-basics]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $series = $crawler->filter('[data-league-wizard-home] input[name$="[home]"][value^="series:"]')->first()->attr('value');
        self::assertNotNull($series);
        $seriesId = substr($series, strlen('series:'));

        // The card names the series and shows the logo it has - a chosen file replaces it
        $this->database->executeStatement("UPDATE competition_series SET logo = 'competitions/aspen-row-logo.png' WHERE id = :id", ['id' => $seriesId]);
        $seriesName = $this->database->fetchOne('SELECT name FROM competition_series WHERE id = :id', ['id' => $seriesId]);
        self::assertIsString($seriesName);
        $crawler = $this->browser->request('GET', '/en/league-wizard');
        $card = $crawler->filter('[data-league-wizard-logo-series="' . $seriesId . '"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('This is the logo of ' . $seriesName, $card->text());
        self::assertStringContainsString('A file you choose replaces it.', $card->text());
        self::assertStringContainsString('aspen-row-logo.png', (string) $card->filter('img')->attr('src'));
        $form = $crawler->filter('form[data-league-wizard-basics]')->form();

        $form[$name . '[name]'] = 'Aspen Row League';
        $form[$name . '[category]'] = RoundCategory::Solo->value;
        $home = $form[$name . '[home]'];
        self::assertInstanceOf(ChoiceFormField::class, $home);
        $home->select($series);
        $path = sys_get_temp_dir() . '/' . uniqid('league-logo-', true) . '.png';
        $image = imagecreatetruecolor(120, 120);
        assert($image !== false);
        imagepng($image, $path);
        $logo = $form[$name . '[logo]'];
        self::assertInstanceOf(FileFormField::class, $logo);
        $logo->upload($path);
        $this->browser->submit($form);
        @unlink($path);

        self::assertResponseStatusCodeSame(303);
        self::assertSame($seriesId, $this->database->fetchOne('SELECT series_id::text FROM league WHERE id = :id', ['id' => $this->leagueId('Aspen Row League')]));
        $stored = $this->database->fetchOne('SELECT logo FROM competition_series WHERE id = :id', ['id' => $seriesId]);
        self::assertIsString($stored);
        self::assertStringStartsWith('competitions/' . $seriesId . '-', $stored);
    }

    public function testWrongAnswersAreRefusedBeforeAnythingIsWritten(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $leagueId = $this->startLeague('Birch Road League', RoundCategory::Team);
        $crawler = $this->browser->request('GET', $this->placesUrl($leagueId));
        $this->showNights($this->placesUrl($leagueId), $this->fill($this->values($crawler, 'form[data-league-wizard-places]'), [
            'places' => [
                ['name' => 'Birch Hall', 'weekday' => '1', 'startTime' => 'evening', 'side' => 'Birch'],
                ['name' => 'birch hall', 'weekday' => '1', 'startTime' => '19:00'],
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
        self::assertStringContainsString('Enter the start time, e.g. 19:00', $text);
        // What cannot be read stays as it was typed
        self::assertStringContainsString('value="evening"', $text);
        self::assertStringContainsString('Say who this place plays for', $text);
        self::assertStringContainsString('This place is listed twice for the same day', $text);
        self::assertStringContainsString('Name at least two groups', $text);
        $this->assertNoInternalWords(new Crawler($text, 'http://localhost'));
        $this->assertShape($leagueId, events: 0, rounds: 0, weeks: 0);
    }

    /**
     * @return list<mixed> the stored `divisionsFrom` and `sideTables`
     */
    private function divisionsAndSides(string $leagueId): array
    {
        return array_values($this->database->fetchAssociative("SELECT rules ->> 'divisionsFrom' AS divisions, rules ->> 'sideTables' AS sides FROM league WHERE id = :id", ['id' => $leagueId]) ?: []);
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

    private function eventId(string $name): string
    {
        $id = $this->database->fetchOne('SELECT id::text FROM competition WHERE name = :name', ['name' => $name]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function eventDates(string $eventId): array
    {
        return $this->database->fetchAssociative('SELECT date_from::date::text AS date_from, date_to::date::text AS date_to FROM competition WHERE id = :id', ['id' => $eventId]) ?: [];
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
        self::assertCount(36, $rows);

        foreach ($rows as $row) {
            self::assertSame('pick', $row['puzzle_format']);
            self::assertSame(1, self::toInt($row['puzzles_to_solve']));
            self::assertSame($size, self::toInt($row['puzzles']));
        }
    }

    /**
     * @return array{scoring: array{key: string}, count: array{key: string, params: array<string, mixed>}, penaltySecondsPerPiece: int, pointsFrom?: string, divisionScoring?: array<string, mixed>}
     */
    private function rules(string $leagueId): array
    {
        $json = $this->database->fetchOne('SELECT rules::text FROM league WHERE id = :id', ['id' => $leagueId]);
        self::assertIsString($json);
        $rules = json_decode($json, true);
        self::assertIsArray($rules);

        /** @var array{scoring: array{key: string}, count: array{key: string, params: array<string, mixed>}, penaltySecondsPerPiece: int, pointsFrom?: string, divisionScoring?: array<string, mixed>} $rules */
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
        $this->browser->request('POST', $url, [$form['name'] => self::sent($form['values'])]);
    }

    /**
     * "Show the nights": the places answers as the GET form sends them - the preview, or the refusals (422)
     *
     * @param array{name: string, values: array<string, mixed>} $form
     */
    private function showNights(string $url, array $form): Crawler
    {
        return $this->browser->request('GET', $url . '?' . http_build_query([$form['name'] => self::sent($form['values'])]));
    }

    /**
     * The preview, then "Create the nights"
     *
     * @param array{name: string, values: array<string, mixed>} $form
     */
    private function createNights(string $url, array $form): void
    {
        $crawler = $this->showNights($url, $form);
        self::assertResponseIsSuccessful();
        $this->browser->submit($crawler->filter('form[data-league-wizard-create-nights]')->form());
    }

    /**
     * Unticked boxes are not sent
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function sent(array $values): array
    {
        foreach ($values as $key => $value) {
            if ($value === '0' && $key === 'awardsNight') {
                unset($values[$key]);
            }
        }

        return $values;
    }

    private function assertNoTeams(Crawler $crawler): void
    {
        self::assertResponseIsSuccessful();
        // "our team" is the site's own people, not the league's
        self::assertDoesNotMatchRegularExpression('/(?<!our )\bteams?\b/u', mb_strtolower($crawler->filter('[data-league-wizard-page]')->text()));
    }

    private function assertNoInternalWords(Crawler $crawler): void
    {
        $text = mb_strtolower($crawler->filter('[data-league-wizard-page]')->text());

        foreach (self::INTERNAL_WORDS as $word) {
            self::assertDoesNotMatchRegularExpression('/\b' . $word . 's?\b/u', $text, sprintf('"%s" shown to the organiser', $word));
        }
    }
}
