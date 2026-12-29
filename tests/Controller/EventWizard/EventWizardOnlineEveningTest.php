<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\EventWizard;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueDoor;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\VenueDoorPasscode;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorWho;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "An online evening" (creation-wizard.md "An online evening"): the entry's card for the team of an organisation with an
 * online venue, the one page, and its one transaction (SetUpOnlineEvening) - the event online under the organisation,
 * every round with online timing (camera, automatic results), each puzzle secret until its stopwatch starts, the join
 * link; Publish or Keep as draft; the same page sent twice creates one event.
 */
final class EventWizardOnlineEveningTest extends WebTestCase
{
    use LiveVideoTesting;

    // Riverbend (us, approved) is created by PLAYER_WITH_STRIPE; PLAYER_REGULAR is not on its team
    private const string TEAM = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FORM = 'online_evening';
    private const string URL = '/en/new-event/online-evening?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND;

    private KernelBrowser $browser;

    private null|string $token = null;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->token = null;
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();
        parent::tearDown();
    }

    public function testOnlyTheTeamOfAnOrganisationWithAVenueIsOffered(): void
    {
        TestingLogin::asPlayer($this->browser, self::TEAM);

        // No venue yet: no card, and the page sends back to the entry
        $this->browser->request('GET', '/en/new-event');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-event-wizard-online-evenings]');
        $this->browser->request('GET', self::URL);
        self::assertResponseRedirects('/en/new-event?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND);

        $this->setUpVenue();
        $crawler = $this->browser->request('GET', '/en/new-event');
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-online-evening="' . OrganizationFixture::ORGANIZATION_RIVERBEND . '"]');
        self::assertCount(1, $card);
        self::assertSame(self::URL, $card->attr('href'));
        self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $card->text());
        // Right after what was left half way, before the series and the cards of something new
        self::assertCount(0, $crawler->filter('[data-event-wizard-your-series] ~ [data-event-wizard-online-evenings]'));

        // Somebody outside the team: no card, no page
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/new-event');
        self::assertSelectorNotExists('[data-event-wizard-online-evenings]');
        $this->browser->request('GET', self::URL);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/en/new-event', (string) $this->browser->getResponse()->headers->get('Location'));
    }

    public function testPublishSetsUpTheWholeEveningOnceAndEndsOnAllSet(): void
    {
        $this->turnLiveVideoOff();
        TestingLogin::asPlayer($this->browser, self::TEAM);
        $this->setUpVenue();

        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        // The few questions: name, day, the zone (the US keeps several clocks), the rounds, the camera (proposed), the
        // organisation's online series under More options; Publish is the bar's button
        self::assertSelectorExists('input[name="' . self::FORM . '[name]"]');
        self::assertSelectorExists('select[name="' . self::FORM . '[timezone]"]');
        self::assertCount(1, $crawler->filter('[data-online-evening-target="list"] > [data-evening-round]'));
        self::assertSame('checked', $crawler->filter('input[name="' . self::FORM . '[cameraMode]"][value="required"]')->attr('checked'));
        self::assertSelectorTextContains('[data-online-evening-camera="required"]', 'Beta');
        self::assertCount(1, $crawler->filter('[data-online-evening-more] select[name="' . self::FORM . '[series]"] option[value="' . OrganizationFixture::SERIES_RIVERBEND_VIRTUAL . '"]'));
        self::assertSelectorExists('template[data-online-evening-target="template"]');
        self::assertSelectorTextContains('[data-event-wizard-publish]', 'Publish');
        self::assertSelectorTextContains('[data-online-evening-defaults]', 'with automatic results and the join link.');
        // The venue's own door lets only the list in: nobody would join by the link, so the first evening does not promise it
        $listOnly = new VenueDoorPolicy(VenueDoorWho::ListOnly, VenueDoorPasscode::Everyone, false, 0, true);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeOnlineVenueDoor(OrganizationFixture::ORGANIZATION_RIVERBEND, $listOnly));
        $line = $this->browser->request('GET', self::URL)->filter('[data-online-evening-defaults]')->text();
        self::assertStringStartsWith('Every round gets online timing with automatic results. ', $line);
        self::assertStringNotContainsString('join link', $line);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeOnlineVenueDoor(OrganizationFixture::ORGANIZATION_RIVERBEND, VenueDoorPolicy::balanced()));
        $draftId = (string) $crawler->filter('input[name="' . self::FORM . '[draftId]"]')->attr('value');
        self::assertTrue(Uuid::isValid($draftId));

        $fields = $this->fields($draftId, [
            ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''],
            ['category' => 'team', 'startTime' => '20:30', 'minutesLimit' => '90', 'teamSize' => '3', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => 'Evening Lighthouse', 'piecesCount' => '1000'],
        ]);
        $this->browser->request('POST', self::URL, $fields);
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/done', 303);

        $event = $this->database()->fetchAssociative('SELECT name, is_draft, is_online, organization_id::text AS organization_id, approved_at IS NOT NULL AS approved, online_join_token, date_from::date::text AS day FROM competition WHERE id = :id', ['id' => $draftId]);
        self::assertIsArray($event);
        self::assertSame('Friday Puzzle Evening', $event['name']);
        self::assertFalse($event['is_draft']);
        self::assertTrue($event['is_online']);
        self::assertTrue($event['approved'], 'an approved organisation\'s team publishes at once');
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND, $event['organization_id']);
        self::assertNotNull($event['online_join_token'], 'the join link is on');
        self::assertSame($this->day()->format('Y-m-d'), $event['day']);

        $rounds = $this->database()->fetchAllAssociative(
            "SELECT cr.name, cr.category, cr.minutes_limit, cr.team_size, cr.timezone, to_char((cr.starts_at AT TIME ZONE 'UTC') AT TIME ZONE cr.timezone, 'HH24:MI') AS local_start,
                    crp.hide_until_round_starts, crp.hide_mode, crp.reveal_mode, o.camera_mode, o.confirmation, o.publishes_itself
             FROM competition_round cr
             JOIN competition_round_puzzle crp ON crp.round_id = cr.id
             JOIN online_round o ON o.round_id = cr.id
             WHERE cr.competition_id = :id ORDER BY cr.starts_at",
            ['id' => $draftId],
        );
        self::assertCount(2, $rounds);
        self::assertSame(['Solo', 'solo', 60, null, 'America/New_York', '19:00'], [$rounds[0]['name'], $rounds[0]['category'], $rounds[0]['minutes_limit'], $rounds[0]['team_size'], $rounds[0]['timezone'], $rounds[0]['local_start']]);
        self::assertSame(['team', 90, 3, '20:30'], [$rounds[1]['category'], $rounds[1]['minutes_limit'], $rounds[1]['team_size'], $rounds[1]['local_start']]);

        foreach ($rounds as $round) {
            self::assertTrue($round['hide_until_round_starts']);
            self::assertSame('entirely', $round['hide_mode']);
            self::assertSame('stopwatch', $round['reveal_mode'], 'secret until the stopwatch starts');
            self::assertSame('required', $round['camera_mode']);
            self::assertSame('automatic', $round['confirmation']);
            self::assertTrue($round['publishes_itself'], 'the venue\'s proposal');
        }

        // The new puzzle exists, kept secret
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM puzzle WHERE name = 'Evening Lighthouse'"));

        // "All set": published, with Online timing among the next steps
        $done = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('/en/online-competitions/' . $draftId . '/links', $done->filter('[data-wizard-done-online-timing]')->attr('href'));
        self::assertSelectorTextContains('[data-wizard-done-online-timing]', 'Online timing');

        // The same page sent again (a double tap) creates nothing more
        $this->browser->request('POST', self::URL, $fields);
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/done', 303);
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM competition WHERE name = 'Friday Puzzle Evening'"));
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM competition_round WHERE competition_id = :id', ['id' => $draftId]));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM puzzle WHERE name = 'Evening Lighthouse'"));

        // Sent again once its day has passed: still "All set", never the page's "this day has passed"
        $this->browser->request('POST', self::URL, $this->fields($draftId, [
            ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''],
        ], day: TestClock::now()->modify('-3 days')->format('d.m.Y')));
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/done', 303);
    }

    /**
     * The page's id is the new event's - an id of somebody else's event is never taken: the page gets a fresh one, and
     * the brands it offers never count that event's secret puzzles (Season One's next round hides PUZZLE_500_03)
     */
    public function testAnotherOrganisersEventIdIsNeverTaken(): void
    {
        TestingLogin::asPlayer($this->browser, self::TEAM);
        $this->setUpVenue();
        $crawler = $this->browser->request('GET', self::URL);
        $brands = (string) $crawler->filter('[data-event-wizard-puzzles-brands-value]')->attr('data-event-wizard-puzzles-brands-value');
        self::assertNotSame('', $brands);

        $this->browser->request('POST', self::URL, $this->fields(EventsPageFixture::EDITION_SPRINT_SEASON, [
            ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => '', 'puzzle' => '', 'piecesCount' => ''],
        ]));
        self::assertResponseStatusCodeSame(422);
        $page = $this->browser->getCrawler();
        self::assertNotSame(EventsPageFixture::EDITION_SPRINT_SEASON, $page->filter('input[name="' . self::FORM . '[draftId]"]')->attr('value'));
        self::assertTrue(Uuid::isValid((string) $page->filter('input[name="' . self::FORM . '[draftId]"]')->attr('value')));
        self::assertSame($brands, $page->filter('[data-event-wizard-puzzles-brands-value]')->attr('data-event-wizard-puzzles-brands-value'), 'no secret puzzle of that event counted');
        self::assertStringNotContainsString(EventsPageFixture::EDITION_SPRINT_SEASON, (string) $this->browser->getResponse()->getContent());
    }

    /**
     * Rounds go in the rows' order: a start earlier than the row before is the next day ("next day" beside it) - also on
     * the night the clocks go forward (US, 12 March 2028 at 2:00 - later than every fixture event of the organisation, so
     * the next evening starts as this one): 22:00 EST, then 01:30 EST and 03:30 EDT the next day; a time the clocks skip
     * is the row's mistake. The next evening starts with the same rows, the next-day ones marked.
     */
    public function testARoundAfterMidnightIsTheNextDayAlsoOnTheNightTheClocksChange(): void
    {
        TestingLogin::asPlayer($this->browser, self::TEAM);
        $this->setUpVenue();
        $draftId = Uuid::uuid7()->toString();
        $row = static fn (string $time): array => ['category' => 'solo', 'startTime' => $time, 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''];

        $this->browser->request('POST', self::URL, $this->fields($draftId, [$row('22:00'), $row('02:30')], day: '11.03.2028'));
        self::assertResponseStatusCodeSame(422);
        $rows = $this->browser->getCrawler()->filter('[data-online-evening-target="list"] > [data-evening-round]');
        self::assertStringContainsString('skipped or repeated', $rows->eq(1)->text());
        self::assertNotNull($rows->eq(0)->filter('[data-evening-next-day]')->attr('hidden'));
        self::assertNull($rows->eq(1)->filter('[data-evening-next-day]')->attr('hidden'));
        self::assertStringContainsString(self::getContainer()->get(TranslatorInterface::class)->trans('event_wizard_evening.next_day', [], null, 'en'), $rows->eq(1)->filter('[data-evening-next-day]')->text());

        $this->browser->request('POST', self::URL, $this->fields($draftId, [
            $row('22:00'),
            ['category' => 'duo', 'startTime' => '01:30', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'piecesCount' => ''],
            ['category' => 'team', 'startTime' => '03:30', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => 'Clock Change Puzzle', 'piecesCount' => '500'],
        ], day: '11.03.2028'));
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/done', 303);
        self::assertSame(
            ['2028-03-12 03:00', '2028-03-12 06:30', '2028-03-12 07:30'],
            $this->database()->fetchFirstColumn("SELECT to_char(starts_at, 'YYYY-MM-DD HH24:MI') FROM competition_round WHERE competition_id = :id ORDER BY starts_at", ['id' => $draftId]),
        );
        // The event's days run to the last round's (the add-result picker reads them): it is still on after midnight
        self::assertSame(
            ['date_from' => '2028-03-11', 'date_to' => '2028-03-12'],
            $this->database()->fetchAssociative('SELECT date_from::date::text AS date_from, date_to::date::text AS date_to FROM competition WHERE id = :id', ['id' => $draftId]),
        );

        $crawler = $this->browser->request('GET', self::URL);
        $rows = $crawler->filter('[data-online-evening-target="list"] > [data-evening-round]');
        self::assertSame(['22:00', '01:30', '03:30'], $rows->each(static fn ($row): string => (string) $row->filter('input[name$="[startTime]"]')->attr('value')));
        self::assertSame([true, false, false], $rows->each(static fn ($row): bool => $row->filter('[data-evening-next-day]')->attr('hidden') !== null));
    }

    /**
     * The last evening's zone is not one the new evening can use (not the country's): its starts come over as the same
     * moments in the new evening's zone, never its wall-clock numbers under another zone
     */
    public function testTheLastEveningsTimesComeOverInTheNewEveningsZone(): void
    {
        TestingLogin::asPlayer($this->browser, self::TEAM);
        $this->setUpVenue();
        $draftId = Uuid::uuid7()->toString();
        $day = TestClock::now()->modify('+400 days');
        $this->browser->request('POST', self::URL, $this->fields($draftId, [
            ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''],
            ['category' => 'solo', 'startTime' => '20:30', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'piecesCount' => ''],
        ], day: $day->format('d.m.Y')));
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/done', 303);
        // The same moments, said in a zone the organisation's country does not have (London = 00:00 and 01:30)
        $this->database()->executeStatement("UPDATE competition_round SET timezone = 'Europe/London' WHERE competition_id = :id", ['id' => $draftId]);

        $crawler = $this->browser->request('GET', self::URL);
        self::assertSame('America/New_York', $crawler->filter('select[name="' . self::FORM . '[timezone]"] option[selected]')->attr('value'));
        $rows = $crawler->filter('[data-online-evening-target="list"] > [data-evening-round]');
        self::assertSame(['19:00', '20:30'], $rows->each(static fn ($row): string => (string) $row->filter('input[name$="[startTime]"]')->attr('value')));
    }

    public function testMistakesAnswer422AndKeepAsDraftResumesAtReview(): void
    {
        TestingLogin::asPlayer($this->browser, self::TEAM);
        $this->setUpVenue();
        $draftId = Uuid::uuid7()->toString();

        // A round without a puzzle, a time that is no time, a day that has passed: said at the field, nothing written
        $fields = $this->fields($draftId, [
            ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => '', 'puzzle' => '', 'piecesCount' => ''],
            ['category' => 'duo', 'startTime' => '25:99', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''],
        ]);
        $this->browser->request('POST', self::URL, $fields);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-evening-round]', 'Choose a puzzle.');
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM competition WHERE id = :id', ['id' => $draftId]));
        // The page keeps both rounds and the event's id
        $crawler = $this->browser->getCrawler();
        self::assertCount(2, $crawler->filter('[data-online-evening-target="list"] > [data-evening-round]'));
        self::assertSame($draftId, $crawler->filter('input[name="' . self::FORM . '[draftId]"]')->attr('value'));

        // A brand without its puzzle, and a new puzzle without its pieces: the row's mistakes too, never a round without one
        $this->browser->request('POST', self::URL, $this->fields($draftId, [
            ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => '', 'piecesCount' => ''],
            ['category' => 'solo', 'startTime' => '20:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => 'A puzzle nobody has', 'piecesCount' => ''],
        ]));
        self::assertResponseStatusCodeSame(422);
        $rows = $this->browser->getCrawler()->filter('[data-online-evening-target="list"] > [data-evening-round]');
        self::assertStringContainsString('Choose a puzzle.', $rows->eq(0)->text());
        self::assertStringContainsString('Enter how many pieces it has.', $rows->eq(1)->text());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM competition WHERE id = :id', ['id' => $draftId]));

        $fields = $this->fields($draftId, [
            ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''],
        ], day: TestClock::now()->modify('-3 days')->format('d.m.Y'));
        $this->browser->request('POST', self::URL, $fields);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Choose today or a later day.');

        // Keep as draft: the wizard's draft, into the chosen series (an online series of the organisation), resumed at Review
        $fields = $this->fields($draftId, [
            ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''],
        ], action: 'draft', series: OrganizationFixture::SERIES_RIVERBEND_VIRTUAL);
        $this->browser->request('POST', self::URL, $fields);
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/done', 303);
        $event = $this->database()->fetchAssociative('SELECT is_draft, series_id::text AS series_id FROM competition WHERE id = :id', ['id' => $draftId]);
        self::assertIsArray($event);
        self::assertTrue($event['is_draft']);
        self::assertSame(OrganizationFixture::SERIES_RIVERBEND_VIRTUAL, $event['series_id']);
    }

    public function testADraftOneTimeEveningContinuesAtReview(): void
    {
        TestingLogin::asPlayer($this->browser, self::TEAM);
        $this->setUpVenue();
        $draftId = Uuid::uuid7()->toString();

        $this->browser->request('POST', self::URL, $this->fields($draftId, [
            ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''],
            ['category' => 'solo', 'startTime' => '20:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'piecesCount' => ''],
        ], action: 'draft'));
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/done', 303);
        // Two rounds of one kind are told apart by their order
        self::assertSame(['Solo 1', 'Solo 2'], $this->database()->fetchFirstColumn('SELECT name FROM competition_round WHERE competition_id = :id ORDER BY starts_at', ['id' => $draftId]));
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM online_round o JOIN competition_round cr ON cr.id = o.round_id WHERE cr.competition_id = :id', ['id' => $draftId]));

        $this->browser->request('GET', '/en/new-event/' . $draftId);
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/review');
        $review = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Secret - revealed when you start the stopwatch', $review->text());
        self::assertSelectorExists('[data-event-wizard-publish]');
    }

    public function testPublishIntoASeriesAndTheNextEveningStartsAsThisOne(): void
    {
        TestingLogin::asPlayer($this->browser, self::TEAM);
        $this->setUpVenue();
        $draftId = Uuid::uuid7()->toString();
        // Later than every online event of the organisation's fixtures: the next evening starts as this one
        $day = TestClock::now()->modify('+400 days');

        // A start that has passed already is the row's mistake
        $this->browser->request('POST', self::URL, $this->fields($draftId, [
            ['category' => 'solo', 'startTime' => '00:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''],
        ], day: TestClock::now()->setTimezone(new \DateTimeZone('America/New_York'))->format('d.m.Y')));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-evening-round]', 'This start has already passed');

        $this->browser->request('POST', self::URL, $this->fields($draftId, [
            ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''],
            ['category' => 'team', 'startTime' => '20:30', 'minutesLimit' => '75', 'teamSize' => '3', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'piecesCount' => ''],
        ], day: $day->format('d.m.Y'), series: OrganizationFixture::SERIES_RIVERBEND_VIRTUAL));
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/done', 303);

        $event = $this->database()->fetchAssociative('SELECT is_draft, series_id::text AS series_id, online_join_token FROM competition WHERE id = :id', ['id' => $draftId]);
        self::assertIsArray($event);
        self::assertFalse($event['is_draft']);
        self::assertSame(OrganizationFixture::SERIES_RIVERBEND_VIRTUAL, $event['series_id']);
        self::assertNotNull($event['online_join_token']);
        self::assertSame(2, $this->rowCount("SELECT COUNT(*) FROM online_round o JOIN competition_round cr ON cr.id = o.round_id JOIN competition_round_puzzle crp ON crp.round_id = cr.id AND crp.reveal_mode = 'stopwatch' WHERE cr.competition_id = :id", ['id' => $draftId]));
        // With the server's live video (the test environment has it): the camera's evening gets video and people see each
        // other (the lounge's puzzle wall needs it, Jan 2026-12-20) - the venue's proposal
        self::assertSame(2, $this->rowCount("SELECT COUNT(*) FROM online_round o JOIN competition_round cr ON cr.id = o.round_id WHERE cr.competition_id = :id AND o.camera_mode = 'required' AND o.confirmation = 'automatic' AND o.video_enabled AND o.participants_see_each_other", ['id' => $draftId]));

        // The next evening opens with these rounds, at these times, in this zone
        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-online-evening-target="list"] > [data-evening-round]');
        self::assertCount(2, $rows);
        self::assertSame('solo', $rows->eq(0)->filter('select[name$="[category]"] option[selected]')->attr('value'));
        self::assertSame('19:00', $rows->eq(0)->filter('input[name$="[startTime]"]')->attr('value'));
        self::assertSame('60', $rows->eq(0)->filter('input[name$="[minutesLimit]"]')->attr('value'));
        self::assertSame('team', $rows->eq(1)->filter('select[name$="[category]"] option[selected]')->attr('value'));
        self::assertSame('20:30', $rows->eq(1)->filter('input[name$="[startTime]"]')->attr('value'));
        self::assertSame('3', $rows->eq(1)->filter('input[name$="[teamSize]"]')->attr('value'));
        self::assertNull($rows->eq(1)->filter('[data-evening-team-size]')->attr('hidden'));
        self::assertCount(0, $rows->filter('[name$="[puzzle][puzzle]"] option[selected][value!=""]'), 'the puzzles are new each evening');
        self::assertSame('America/New_York', $crawler->filter('select[name="' . self::FORM . '[timezone]"] option[selected]')->attr('value'));
        self::assertSelectorTextContains('[data-online-evening-prefill]', 'Friday Puzzle Evening');
        self::assertSelectorTextContains('[data-online-evening-defaults]', 'as at Friday Puzzle Evening, and the join link is on.');
    }

    /**
     * What the organiser changed for one evening is there the next time: per round from the round of the same kind (a kind it
     * had not: from its last round), the event's door, lounge and stage - and never what belongs to that evening alone
     */
    public function testTheNextEveningIsSetAsTheLastOne(): void
    {
        TestingLogin::asPlayer($this->browser, self::TEAM);
        $this->setUpVenue();
        $solo = ['category' => 'solo', 'startTime' => '19:00', 'minutesLimit' => '60', 'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''];
        $team = ['category' => 'team', 'startTime' => '20:30', 'minutesLimit' => '75', 'teamSize' => '3', 'puzzle' => PuzzleFixture::PUZZLE_500_02] + $solo;
        $pairs = ['category' => 'duo', 'startTime' => '22:00', 'puzzle' => PuzzleFixture::PUZZLE_500_03] + $solo;

        // Later than every online event of the fixtures
        $last = Uuid::uuid7()->toString();
        $this->browser->request('POST', self::URL, $this->fields($last, [$solo, $team], day: TestClock::now()->modify('+400 days')->format('d.m.Y')));
        self::assertResponseRedirects('/en/new-event/' . $last . '/done', 303);
        self::assertSame(['spectators_allowed' => false, 'broadcast_enabled' => false, 'stage_screen_share' => true], $this->stageOf($last), 'the presets of a first one');

        $this->database()->executeStatement(
            "UPDATE online_round o SET unofficial_days = 3, extra_minutes = CASE cr.category WHEN 'solo' THEN 10 ELSE 20 END, asks_ready = false, publishes_itself = false, join_closes = 'round_end',
                unfinished_measure = 'placed', missing_piece_rule = 'penalty_5s', confirmation = 'review', participants_see_each_other = false,
                advance_access = 'everybody', advance_after_days = 7, advance_from = (cr.starts_at - INTERVAL '10 days')::date, youtube_url = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'
             FROM competition_round cr WHERE cr.id = o.round_id AND cr.competition_id = :id",
            ['id' => $last],
        );
        $door = '{"who": "list", "passcode": "everyone", "qr": false, "remember_days": 0, "account": true, "signed_in": "wait"}';
        $this->database()->executeStatement("UPDATE competition SET online_lounge_opens = 'nobody', online_door = :door WHERE id = :id", ['id' => $last, 'door' => $door]);
        $this->database()->executeStatement(
            "UPDATE online_stage_settings SET spectators_allowed = true, stage_screen_share = false, broadcast_enabled = true, broadcast_enabled_at = '2020-01-01 10:00:00',
                program_token_hash = 'the-hash-of-another-evening', youtube_url = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'
             WHERE competition_id = :id",
            ['id' => $last],
        );
        self::getContainer()->get('doctrine')->getManager()->clear();

        $page = $this->browser->request('GET', self::URL);
        $line = $page->filter('[data-online-evening-defaults]')->text();
        self::assertStringContainsString('Online timing is set as at Friday Puzzle Evening.', $line);
        self::assertStringNotContainsString('join link', $line, 'the door that comes along lets only the list in: nobody joins by the link');

        $next = Uuid::uuid7()->toString();
        $this->browser->request('POST', self::URL, $this->fields($next, [$solo, $team, $pairs], day: TestClock::now()->modify('+430 days')->format('d.m.Y')));
        self::assertResponseRedirects('/en/new-event/' . $next . '/done', 303);

        $rounds = $this->settingsOf($next);
        self::assertSame(['solo', 'team', 'duo'], array_column($rounds, 'category'));
        self::assertSame([10, 20, 20], array_column($rounds, 'extra_minutes'));
        self::assertSame([7, 7, 7], array_column($rounds, 'advance_after_days'));

        foreach ($rounds as $round) {
            self::assertIsString($round['category']);
            self::assertSame(
                [3, false, false, 'round_end', 'placed', 'penalty_5s', 'required', 'review', true, false, 'everybody', 10, true, null],
                [$round['unofficial_days'], $round['asks_ready'], $round['publishes_itself'], $round['join_closes'], $round['unfinished_measure'], $round['missing_piece_rule'], $round['camera_mode'], $round['confirmation'], $round['video_enabled'], $round['participants_see_each_other'], $round['advance_access'], $round['days_ahead'], $round['join_open'], $round['youtube_url']],
                $round['category'],
            );
        }

        $event = $this->database()->fetchAssociative('SELECT online_lounge_opens, online_door::text AS door, online_join_token FROM competition WHERE id = :id', ['id' => $next]);
        self::assertIsArray($event);
        self::assertSame('nobody', $event['online_lounge_opens']);
        self::assertIsString($event['door']);
        self::assertEquals(json_decode($door), json_decode($event['door']));
        self::assertNotNull($event['online_join_token'], 'a link of its own');
        self::assertSame(['spectators_allowed' => true, 'broadcast_enabled' => true, 'stage_screen_share' => false], $this->stageOf($next));
        self::assertSame(
            1,
            $this->database()->fetchOne("SELECT COUNT(*) FROM online_stage_settings WHERE competition_id = :id AND broadcast_enabled_at > '2020-01-02' AND program_token_hash IS NULL AND youtube_url IS NULL", ['id' => $next]),
            'the Broadcast is on from now, with no program link and no stream of the last evening',
        );

        // Without the camera this time: what only a camera round has stays the proposal, the rest comes along
        $simple = Uuid::uuid7()->toString();
        $fields = $this->fields($simple, [$solo], day: TestClock::now()->modify('+460 days')->format('d.m.Y'));
        $fields[self::FORM] = ['cameraMode' => 'none'] + (is_array($fields[self::FORM]) ? $fields[self::FORM] : []);
        $this->browser->request('POST', self::URL, $fields);
        self::assertResponseRedirects('/en/new-event/' . $simple . '/done', 303);
        $round = $this->settingsOf($simple)[0];
        self::assertSame(['none', 'automatic', false, 10, 3], [$round['camera_mode'], $round['confirmation'], $round['video_enabled'], $round['extra_minutes'], $round['unofficial_days']]);
        self::assertSame('checked', $this->browser->request('GET', self::URL)->filter('input[name="' . self::FORM . '[cameraMode]"][value="none"]')->attr('checked'), 'and the next one starts without it');
    }

    /**
     * @return list<array<string, mixed>> the event's online rounds by start
     */
    private function settingsOf(string $competitionId): array
    {
        return $this->database()->fetchAllAssociative(
            'SELECT cr.category, o.*, cr.starts_at::date - o.advance_from AS days_ahead FROM online_round o JOIN competition_round cr ON cr.id = o.round_id WHERE cr.competition_id = :id ORDER BY cr.starts_at',
            ['id' => $competitionId],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function stageOf(string $competitionId): array
    {
        return $this->database()->fetchAssociative('SELECT spectators_allowed, broadcast_enabled, stage_screen_share FROM online_stage_settings WHERE competition_id = :id', ['id' => $competitionId]) ?: [];
    }

    /**
     * @param list<array<string, string>> $rounds
     * @return array<string, mixed> as the page posts them (nested, as PHP reads the field names)
     */
    private function fields(string $draftId, array $rounds, null|string $day = null, string $action = 'publish', string $series = '', string $timezone = 'America/New_York'): array
    {
        if ($this->token === null) {
            $crawler = $this->browser->request('GET', self::URL);
            self::assertResponseIsSuccessful();
            $this->token = (string) $crawler->filter('input[name="' . self::FORM . '[_token]"]')->attr('value');
        }

        $form = [
            '_token' => $this->token,
            'draftId' => $draftId,
            'name' => 'Friday Puzzle Evening',
            'day' => $day ?? $this->day()->format('d.m.Y'),
            'timezone' => $timezone,
            'cameraMode' => 'required',
            'description' => '',
            'series' => $series,
            'rounds' => [],
        ];

        foreach ($rounds as $index => $round) {
            $form['rounds'][$index] = [
                'category' => $round['category'],
                'startTime' => $round['startTime'],
                'minutesLimit' => $round['minutesLimit'],
                'teamSize' => $round['teamSize'] ?? '4',
                'puzzle' => ['brand' => $round['brand'], 'puzzle' => $round['puzzle'], 'piecesCount' => $round['piecesCount']],
            ];
        }

        return [self::FORM => $form, 'action' => $action];
    }

    private function day(): \DateTimeImmutable
    {
        return TestClock::now()->modify('+10 days');
    }

    private function setUpVenue(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SetUpOnlineVenue(Uuid::uuid7()->toString(), OrganizationFixture::ORGANIZATION_RIVERBEND));
    }

    /**
     * @param array<string, string> $parameters
     */
    private function rowCount(string $sql, array $parameters = []): int
    {
        $count = $this->database()->fetchOne($sql, $parameters);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
