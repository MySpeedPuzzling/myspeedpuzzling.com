<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Controller\LeagueWizard\LeagueWizardPlacesController;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A league an organiser sets up herself (creation-wizard.md "A league"): pairs, two sides in two time zones, one side
 * playing on two weekdays at two places, a week without puzzling in the middle and an awards night on a day of her own -
 * walked from the first step to the published league; and the answers people get wrong at "Where and when do you play?",
 * each with what to do next. Made-up names only.
 */
final class LeagueWizardCompetingPlacesTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $database;
    private null|string $country = null;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
    }

    /**
     * Organisers follow a guide written for this step (creation-wizard.md "A league"): its questions keep their order.
     */
    public function testTheQuestionsStandInTheOrderOfTheGuide(): void
    {
        $leagueId = $this->startLeague('Guide Order League');
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/places');
        $names = [];

        foreach ($crawler->filter('form[data-league-wizard-places]')->filter('input, select')->each(static fn (Crawler $field): string => (string) $field->attr('name')) as $name) {
            if (preg_match('/^places\[(\w+)\](?:\[0\]\[(\w+)\])?/', $name, $parts) === 1) {
                $names[$parts[2] ?? $parts[1]] = true;
            }
        }

        $expected = ['sides', 'name', 'weekday', 'startTime', 'timezone', 'side', 'country', 'firstNight', 'weeks', 'awardsNight', 'awardsDate', 'minutesLimit', 'hasDivisions'];
        self::assertSame($expected, array_values(array_intersect(array_keys($names), $expected)));
    }

    public function testSixNightsWithABreakTwoSidesAndAnAwardsNight(): void
    {
        $leagueId = $this->startLeague('Two Shores Pairs League');
        $answers = $this->twoSides([
            'skippedWeeks' => ['2027-02-08'],
            'awardsNight' => '1',
            'awardsDate' => '2027-03-09',
        ]);

        $crawler = $this->showNights($leagueId, $answers);
        self::assertResponseIsSuccessful();

        // Before anything is written: the season, the week left out, the awards night, the places of each side
        $preview = $crawler->filter('[data-league-wizard-preview]');
        self::assertSame('6 weeks · Mon, 18 Jan 2027 – Thu, 4 Mar 2027', trim((string) preg_replace('/\s+/u', ' ', $preview->filter('[data-league-wizard-preview-season]')->text())));
        self::assertSame('Weeks without puzzling: 8 Feb', $preview->filter('[data-league-wizard-skipped]')->text());
        self::assertSame('Awards night: Tue, 9 Mar 2027', $preview->filter('[data-league-wizard-awards-night]')->text());
        self::assertStringContainsString('18 nights', $preview->text());
        self::assertSame(
            ['North Shore' => ['Harbour Hall', 'Old Mill'], 'South Shore' => ['Garden Room']],
            $this->placesBySide($preview),
        );
        // ...and the same weeks in the strip: the played ones numbered without a gap
        self::assertSame(
            ['2027-01-18' => 'Week 1', '2027-01-25' => 'Week 2', '2027-02-01' => 'Week 3', '2027-02-08' => 'No puzzling', '2027-02-15' => 'Week 4', '2027-02-22' => 'Week 5', '2027-03-01' => 'Week 6'],
            $this->strip($crawler),
        );

        $this->browser->submit($preview->filter('form[data-league-wizard-create-nights]')->form());
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');

        // One event of both sides, from the first night to the awards night, in the country answered here
        self::assertSame([['Two Shores Pairs League', '2027-01-18', '2027-03-09', 'us']], $this->rows(
            'SELECT DISTINCT c.name, c.date_from::date::text, c.date_to::date::text, c.location_country_code FROM competition c JOIN competition_round cr ON cr.competition_id = c.id JOIN league_week_round lwr ON lwr.round_id = cr.id JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id',
            $leagueId,
        ));
        // The weeks: none on 8 February, the awards night last and never counted
        self::assertSame(
            [['2027-01-18', true, 3], ['2027-01-25', true, 3], ['2027-02-01', true, 3], ['2027-02-15', true, 3], ['2027-02-22', true, 3], ['2027-03-01', true, 3], ['2027-03-09', false, 0]],
            $this->rows('SELECT lw.starts_on::date::text, lw.counts, (SELECT COUNT(*) FROM league_week_round lwr WHERE lwr.week_id = lw.id) FROM league_week lw WHERE lw.league_id = :id ORDER BY lw.position', $leagueId),
        );
        // Week 4 is the one after the break: 18:00 at each place's own clock, every night for the place's side
        self::assertSame(
            [
                ['Week 4 - Harbour Hall', 'North Shore', '2027-02-15 18:00'],
                ['Week 4 - Old Mill', 'North Shore', '2027-02-16 18:00'],
                ['Week 4 - Garden Room', 'South Shore', '2027-02-18 18:30'],
            ],
            $this->rows(
                "SELECT cr.name, g.name, to_char(cr.starts_at AT TIME ZONE 'UTC' AT TIME ZONE cr.timezone, 'YYYY-MM-DD HH24:MI') FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id
                JOIN competition_round cr ON cr.id = lwr.round_id JOIN league_group g ON g.id = lwr.league_group_id WHERE lw.league_id = :id AND cr.name LIKE 'Week 4%' ORDER BY cr.starts_at",
                $leagueId,
            ),
        );
        self::assertSame(
            [['Garden Room', 'America/Denver'], ['Harbour Hall', 'America/Chicago'], ['Old Mill', 'America/Chicago']],
            $this->rows('SELECT DISTINCT lwr.place, cr.timezone FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id ORDER BY lwr.place', $leagueId),
        );

        // Six nights count, not the awards night: all but one are proposed
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/scoring');
        self::assertSame('5', $crawler->filter('input[name$="[bestOf]"]')->attr('value'));
        // …and which they are: the break named, so nobody counts the gap as a night
        self::assertSame(
            "Your 6 nights are in the weeks of 18\u{a0}Jan, 25\u{a0}Jan, 1\u{a0}Feb, 15\u{a0}Feb, 22\u{a0}Feb, 1\u{a0}Mar (no puzzling in the week of 8\u{a0}Feb)",
            $crawler->filter('[data-league-wizard-counting-nights]')->text(),
        );

        // Continued later: the same season, read from what is stored
        foreach (['places', 'review'] as $step) {
            $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/' . $step);
            self::assertResponseIsSuccessful();
            $text = $crawler->filter('[data-league-wizard-page]')->text();
            self::assertStringContainsString('6 weeks', $text, $step);
            self::assertStringContainsString('Weeks without puzzling: 8 Feb', $text, $step);
            self::assertStringContainsString('Awards night: Tue, 9 Mar 2027', $text, $step);
            self::assertStringContainsString('North Shore: Harbour Hall, Old Mill South Shore: Garden Room', $crawler->filter('[data-league-wizard-side-places]')->text(), $step);
        }

        $this->browser->submit($crawler->filter('form[data-league-wizard-publish]')->form());
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/done');
        self::assertNotNull($this->database->fetchOne('SELECT published_at FROM league WHERE id = :id', ['id' => $leagueId]));

        // The weeks can still be changed afterwards, the awards night among them
        $crawler = $this->browser->request('GET', '/en/manage-league/' . $leagueId . '/weeks');
        self::assertResponseIsSuccessful();
        $this->browser->submit($crawler->filter('form[data-league-weeks-form]')->form());
        self::assertResponseRedirects('/en/manage-league/' . $leagueId . '/weeks');
        self::assertSame([['Awards night', '2027-03-09', false]], $this->rows('SELECT name, starts_on::date::text, counts FROM league_week WHERE league_id = :id AND NOT counts', $leagueId));
    }

    public function testEveryRefusalSaysWhatToDoNext(): void
    {
        $leagueId = $this->startLeague('Two Shores Draft League');

        // Only places of one side so far, its nights typed the way people type them, both sides named as groups
        $answers = $this->twoSides([
            'places' => [
                ['name' => 'Harbour Hall', 'weekday' => '1', 'startTime' => '1800', 'timezone' => 'America/Chicago', 'side' => 'North Shore'],
                ['name' => 'Old Mill', 'weekday' => '2', 'startTime' => '6 pm', 'timezone' => 'America/Chicago', 'side' => 'north shore'],
            ],
            'hasDivisions' => '1',
            'divisions' => ['North Shore', 'South Shore'],
        ]);
        $crawler = $this->showNights($leagueId, $answers);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['18:00', '18:00'], $crawler->filter('[data-optional-rows-target="rows"] [data-league-wizard-place] input[name$="[startTime]"]')->each(static fn (Crawler $input): null|string => $input->attr('value')));
        $missing = $crawler->filter('[data-league-wizard-one-side]');
        self::assertNull($missing->attr('hidden'));
        self::assertSame('Only North Shore has a place so far. Add the place of the other side.', $missing->text());
        // Right beside the button that adds it
        self::assertCount(1, $missing->closest('div')?->filter('[data-league-wizard-add-place]') ?? []);

        // The other side's place added: what is left are the groups that are the sides already
        $answers['places'][] = ['name' => 'Garden Room', 'weekday' => '4', 'startTime' => '6:30 PM', 'timezone' => 'America/Denver', 'side' => 'South Shore'];
        $crawler = $this->showNights($leagueId, $answers);
        self::assertResponseStatusCodeSame(422);
        self::assertNotNull($crawler->filter('[data-league-wizard-one-side]')->attr('hidden'));
        self::assertStringContainsString("You don't need them for North Shore, South Shore", $crawler->filter('[data-league-wizard-page]')->text());

        // One click: the same answers without the groups - the nights are shown, every place kept
        $button = $crawler->filter('[data-league-wizard-remove-groups]');
        self::assertSame('places[' . LeagueWizardPlacesController::REMOVE_GROUPS . ']', $button->attr('name'));
        $crawler = $this->browser->submit($button->form());
        self::assertResponseIsSuccessful();
        self::assertSame(['North Shore' => ['Harbour Hall', 'Old Mill'], 'South Shore' => ['Garden Room']], $this->placesBySide($crawler->filter('[data-league-wizard-preview]')));

        // Real groups - levels - stay possible beside the sides
        $this->showNights($leagueId, ['divisions' => ['Competitive', 'Development']] + $answers);
        self::assertResponseIsSuccessful();

        // An awards night before the last night
        $this->showNights($leagueId, ['hasDivisions' => '0', 'awardsNight' => '1', 'awardsDate' => '2027-02-20'] + $answers);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The awards night cannot be before the last night.', (string) $this->browser->getResponse()->getContent());
        self::assertSame([], $this->rows('SELECT id FROM league_week WHERE league_id = :id', $leagueId));
    }

    public function testTheWeekStripIsReadAgainWhileTheAnswersAreIncomplete(): void
    {
        $leagueId = $this->startLeague('Two Shores Strip League');
        $query = http_build_query([LeagueWizardPlacesController::FORM => [
            'firstNight' => '2027-01-18',
            'weeks' => '3',
            'skippedWeeks' => ['2027-01-25'],
            'places' => [['name' => '', 'weekday' => '2', 'startTime' => '']],
        ]]);
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/places?' . $query, server: ['HTTP_TURBO_FRAME' => LeagueWizardPlacesController::SEASON_FRAME]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertCount(0, $crawler->filter('form'));
        self::assertSame(['2027-01-18' => 'Week 1', '2027-01-25' => 'No puzzling', '2027-02-01' => 'Week 2', '2027-02-08' => 'Week 3'], $this->strip($crawler));
        self::assertNotNull($crawler->filter('[data-league-wizard-week="2027-01-25"] input')->attr('checked'));
        // The first week cannot be left out - that is another first night
        self::assertCount(0, $crawler->filter('[data-league-wizard-week="2027-01-18"] input'));

        // Nothing to show before the season is known
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/places');
        self::assertCount(0, $crawler->filter('[data-league-wizard-season]'));
    }

    public function testOnePlaceOnTwoDaysIsOneEventWithANightEachDay(): void
    {
        $leagueId = $this->startLeague('Harbour Pairs League');
        $answers = $this->twoSides([
            'sides' => '0',
            'weeks' => '2',
            'places' => [
                ['name' => 'Harbour Hall', 'weekday' => '1', 'startTime' => '18:00', 'timezone' => 'America/Chicago'],
                ['name' => 'Harbour Hall', 'weekday' => '2', 'startTime' => '18:00', 'timezone' => 'America/Chicago'],
            ],
        ]);
        $crawler = $this->showNights($leagueId, $answers);
        self::assertResponseIsSuccessful();
        $this->browser->submit($crawler->filter('form[data-league-wizard-create-nights]')->form());
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');

        self::assertSame(
            [
                ['Harbour Pairs League', 'Week 1 - Harbour Hall (Monday)', 'Harbour Hall (Monday)'],
                ['Harbour Pairs League', 'Week 1 - Harbour Hall (Tuesday)', 'Harbour Hall (Tuesday)'],
                ['Harbour Pairs League', 'Week 2 - Harbour Hall (Monday)', 'Harbour Hall (Monday)'],
                ['Harbour Pairs League', 'Week 2 - Harbour Hall (Tuesday)', 'Harbour Hall (Tuesday)'],
            ],
            $this->rows('SELECT c.name, cr.name, lwr.place FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id JOIN competition c ON c.id = cr.competition_id WHERE lw.league_id = :id ORDER BY cr.starts_at', $leagueId),
        );
    }

    /**
     * "The day changes" (docs/features/leagues/README.md "A night whose day is not known yet"): appended after the
     * weekdays, never a weekday itself; each played week may get its day in the strip (a day of that week only), a week
     * without one is created with its day not known yet - its week's first day at the place's time, never a made-up day.
     */
    public function testAPlaceWhoseDayChangesKeepsItsWeekUntilADayIsPicked(): void
    {
        $leagueId = $this->startLeague('Lantern Loft Pairs League');
        $crawler = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/places');
        // The guide's choices keep their words and order - the new one is only appended
        self::assertSame(
            ['Pick a day', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday', 'Varies'],
            $crawler->filter('select[name="places[places][0][weekday]"] option')->each(static fn (Crawler $option): string => $option->text()),
        );

        $place = ['name' => 'Lantern Loft', 'weekday' => '8', 'startTime' => '19:00', 'timezone' => 'America/Chicago'];
        $answers = $this->twoSides(['sides' => '0', 'weeks' => '3', 'places' => [$place + ['days' => ['2027-01-25' => '2027-01-28', '2027-02-01' => '2027-01-28']]]]);

        // A day of another week is asked again, on the place
        $crawler = $this->showNights($leagueId, $answers);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Pick a day of week 3', $crawler->filter('[data-league-wizard-place]')->text());

        $answers = $this->twoSides(['sides' => '0', 'weeks' => '3', 'places' => [$place + ['days' => ['2027-01-25' => '2027-01-28', '2027-02-01' => '']]]]);
        $crawler = $this->showNights($leagueId, $answers);
        self::assertResponseIsSuccessful();
        // The season counts the changing place's weeks whole; the preview says the weeks of the nights without a day
        self::assertSame('3 weeks · Mon, 18 Jan 2027 – Sun, 7 Feb 2027', trim((string) preg_replace('/\s+/u', ' ', $crawler->filter('[data-league-wizard-preview-season]')->text())));
        self::assertStringContainsString('Nights in the weeks of 18 Jan – 1 Feb, at 19:00, Central Time (Chicago)', $crawler->filter('[data-league-wizard-preview-place]')->text());
        // The short choice's meaning is the heading of its days
        self::assertStringContainsString('Lantern Loft: the day changes from week to week', $crawler->filter('[data-league-wizard-changing-days="0"] legend')->text());
        // A day per played week in the strip, the picked one kept, only that week's days offered
        $days = $crawler->filter('[data-league-wizard-changing-days="0"]');
        self::assertSame(['2027-01-18', '2027-01-25', '2027-02-01'], $days->filter('[data-league-wizard-changing-day]')->each(static fn (Crawler $day): string => (string) $day->attr('data-league-wizard-changing-day')));
        $picked = $days->filter('input[name="places[places][0][days][2027-01-25]"]');
        self::assertSame('2027-01-28', $picked->attr('value'));
        self::assertStringContainsString('"minDate":"2027-01-25","maxDate":"2027-01-31"', (string) $picked->attr('data-datepicker-options'));

        $this->browser->submit($crawler->filter('form[data-league-wizard-create-nights]')->form());
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');

        // Weeks 1 and 3: the week's first day at 19:00 Chicago, the day not known; week 2: the day picked
        self::assertSame(
            [
                ['Week 1', '2027-01-19 01:00:00', false],
                ['Week 2', '2027-01-29 01:00:00', true],
                ['Week 3', '2027-02-02 01:00:00', false],
            ],
            $this->rows("SELECT cr.name, to_char(cr.starts_at, 'YYYY-MM-DD HH24:MI:SS'), cr.day_known FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id ORDER BY cr.starts_at", $leagueId),
        );
        // The event lasts until the last day of the last week
        self::assertSame([['2027-01-18', '2027-02-07']], $this->rows("SELECT DISTINCT to_char(c.date_from, 'YYYY-MM-DD'), to_char(c.date_to, 'YYYY-MM-DD') FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id JOIN competition c ON c.id = cr.competition_id WHERE lw.league_id = :id", $leagueId));
    }

    private function startLeague(string $name): string
    {
        $crawler = $this->browser->request('GET', '/en/league-wizard');
        $form = $crawler->filter('form[data-league-wizard-basics]')->form();
        $root = $form->getFormNode()->getAttribute('name');
        /** @var array<string, mixed> $values */
        $values = $form->getPhpValues()[$root] ?? [];
        $this->browser->request('POST', '/en/league-wizard', [$root => ['name' => $name, 'category' => RoundCategory::Duo->value, 'home' => 'new'] + $values]);
        self::assertResponseStatusCodeSame(303);
        $id = $this->database->fetchOne('SELECT id::text FROM league WHERE name = :name', ['name' => $name]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * North Shore on Mondays and Tuesdays, South Shore on Thursdays an hour further west
     *
     * @param array<string, mixed> $answers
     *
     * @return array<string, mixed>&array{places: array<int, array<string, string>>}
     */
    private function twoSides(array $answers): array
    {
        /** @var array<string, mixed>&array{places: array<int, array<string, string>>} $all */
        $all = $answers + [
            'sides' => '1',
            'places' => [
                ['name' => 'Harbour Hall', 'weekday' => '1', 'startTime' => '1800', 'timezone' => 'America/Chicago', 'side' => 'North Shore'],
                ['name' => 'Old Mill', 'weekday' => '2', 'startTime' => '6:00 PM', 'timezone' => 'America/Chicago', 'side' => 'North Shore'],
                ['name' => 'Garden Room', 'weekday' => '4', 'startTime' => '6:30pm', 'timezone' => 'America/Denver', 'side' => 'South Shore'],
            ],
            'firstNight' => '2027-01-18',
            'weeks' => '6',
            'minutesLimit' => '90',
            'hasDivisions' => '0',
        ];

        return $all;
    }

    /**
     * @param array<string, mixed> $answers
     */
    private function showNights(string $leagueId, array $answers): Crawler
    {
        $url = '/en/league-wizard/' . $leagueId . '/places';
        // Countries are offered by position, not by code
        $this->country ??= $this->browser->request('GET', $url)->filter('select[name="places[country]"] option')
            ->reduce(static fn (Crawler $option): bool => $option->attr('data-icon') === 'fi fi-us')->first()->attr('value');

        return $this->browser->request('GET', $url . '?' . http_build_query([LeagueWizardPlacesController::FORM => ['country' => $this->country] + $answers]));
    }

    /**
     * @return array<string, list<string>>
     */
    private function placesBySide(Crawler $preview): array
    {
        $sides = [];

        $preview->filter('[data-league-wizard-preview-side]')->each(static function (Crawler $side) use (&$sides): void {
            $sides[(string) $side->attr('data-league-wizard-preview-side')] = $side->filter('[data-league-wizard-preview-place] > span:first-child')->each(static fn (Crawler $place): string => $place->text());
        });

        return $sides;
    }

    /**
     * @return array<string, string>
     */
    private function strip(Crawler $crawler): array
    {
        $weeks = [];

        $crawler->filter('[data-league-wizard-week]')->each(static function (Crawler $week) use (&$weeks): void {
            $weeks[(string) $week->attr('data-league-wizard-week')] = $week->filter('.lw-week-label')->text();
        });

        return $weeks;
    }

    /**
     * @return list<list<mixed>>
     */
    private function rows(string $sql, string $leagueId): array
    {
        return $this->database->fetchAllNumeric($sql, ['id' => $leagueId]);
    }
}
