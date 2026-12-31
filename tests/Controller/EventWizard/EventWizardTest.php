<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\EventWizard;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardEntryChoice;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * The event creation wizard's one-round path (W1, docs/features/competitions-management/toolkit/
 * W-creation-wizard-research.md §3.1-§3.4, §3.9): the redirect from "Add event" (every player, no flag), the entry screen, Basics
 * (the draft + its single round), Puzzle & format (one transaction - SetUpEventWizardRound) and Review.
 */
final class EventWizardTest extends WebTestCase
{
    private const string ORGANISER = PlayerFixture::PLAYER_REGULAR;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testEveryOrganiserIsLedFromAddEventToTheWizardWithoutAClassicForm(): void
    {
        // A normal organiser (not an admin): the wizard is THE way to add an event, no flag
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        $this->browser->request('GET', '/en/add-event');
        self::assertResponseRedirects('/en/new-event', 302);

        $this->browser->request('GET', '/en/new-event');
        self::assertResponseIsSuccessful();
        // No "Use the classic form" (retired 2026-11-18) - its old address leads here too
        self::assertSelectorNotExists('[data-event-wizard-classic]');
        self::assertStringNotContainsString('classic=1', (string) $this->browser->getResponse()->getContent());

        $this->browser->request('GET', '/en/add-event?classic=1');
        self::assertResponseRedirects('/en/new-event', 302);
    }

    public function testAnAdminHasTheWizardToo(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->browser->request('GET', '/en/add-event');
        self::assertResponseRedirects('/en/new-event', 302);

        $this->browser->request('GET', '/en/new-event');
        self::assertResponseIsSuccessful();
    }

    public function testAddEventLeadsToTheEntryKeepingTheOrganization(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->browser->request('GET', '/en/add-event?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertResponseRedirects('/en/new-event?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, 302);

        $crawler = $this->browser->request('GET', '/en/new-event?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertResponseIsSuccessful();
        // Every card is a link to its first step and takes the organization along
        $cards = $crawler->filter('a.wz-way-card');
        self::assertCount(count(EventWizardEntryChoice::cases()), $cards);

        foreach ($cards->links() as $link) {
            self::assertStringContainsString('organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, $link->getUri());
        }

        // Back of the first step leads to the same address: a browser goes back to it, the apps close the step's screen
        $back = $this->browser->click($cards->first()->link())->filter('[data-wizard-back]');
        self::assertSame('/en/new-event?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, $back->attr('href'));
        self::assertSame('page-back#back', $back->attr('data-action'));

        // "Copy one of your events" - the organiser's events, each linking its Duplicate form (W4's GET)
        self::assertGreaterThan(0, $crawler->filter('[data-event-wizard-copy] a[href*="/en/duplicate-event/"]')->count());
        self::assertLessThanOrEqual(5, $crawler->filter('[data-event-wizard-copy] li')->count());

        // A POST of the retired classic form (a tab left open) creates nothing: 303 to the wizard, the organization kept
        $before = $this->competitionIds();
        $this->browser->request('POST', '/en/add-event?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, ['competition_form' => ['name' => 'Left Open']]);
        self::assertResponseRedirects('/en/new-event?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, 303);
        self::assertSame($before, $this->competitionIds());
    }

    public function testAPlayerWithoutOrganizationOrSeriesIsAskedForNeither(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        $crawler = $this->browser->request('GET', '/en/new-event');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[name="organization"]');
        // Nothing to choose and nothing to press after it
        self::assertCount(0, $crawler->filter('input[name="kind"], .wz-bar'));

        $this->browser->request('GET', '/en/new-event/basics');
        self::assertSelectorNotExists('[data-event-wizard-belongs]');
        // No draft yet: nothing to finish later
        self::assertSelectorNotExists('[name$="[later]"]');
        // "More details" says which logos work (LogoUpload)
        self::assertSelectorTextContains('#event_wizard_basics_form_logo_help', 'JPG, PNG, GIF or WebP, up to 5 MB.');
    }

    public function testTheOrganizationIsAskedOnBasicsUnlessTheAddressNamesIt(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->browser->request('GET', '/en/new-event/basics?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertSelectorNotExists('[data-event-wizard-organization-field]');

        $competitionId = $this->startDraft(['organizationId' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        self::assertNotNull($competitionId);
        $organizationOf = fn (): mixed => $this->database()->fetchOne('SELECT organization_id::text FROM competition WHERE id = :id', ['id' => $competitionId]);
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND, $organizationOf());

        // ...and changed there later
        $basics = '/en/new-event/' . $competitionId . '/basics';
        $form = $this->browser->request('GET', $basics)->filter('form[name="event_wizard_basics_form"]')->form();
        $values = $form->getPhpValues();
        $this->browser->submit($form, ['event_wizard_basics_form[organizationId]' => '']);
        self::assertNull($organizationOf());

        // A page opened before the question stood here leaves the organization alone
        $this->database()->executeStatement('UPDATE competition SET organization_id = :organization WHERE id = :id', ['organization' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => $competitionId]);
        self::assertIsArray($values['event_wizard_basics_form']);
        unset($values['event_wizard_basics_form']['organizationId'], $values['event_wizard_basics_form']['partOfSeries']);
        $this->browser->request('POST', $basics, $values);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND, $organizationOf());
    }

    /**
     * creation-wizard.md "Back to review": a step opened by Review's Edit saves and is back at once
     */
    public function testEditFromReviewSavesAndGoesBackToReview(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);
        $review = '/en/new-event/' . $competitionId . '/review';

        $crawler = $this->browser->request('GET', $review);
        $links = $crawler->filter('[data-event-wizard-review] a[href*="from=review"]')->extract(['href']);
        self::assertCount(4, $links, 'the event, the round, its name, the extras');

        foreach (['basics', 'puzzle', 'extras'] as $step) {
            $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/' . $step . '?from=review');
            $this->browser->submit($crawler->selectButton('Save and back to review')->form());
            self::assertResponseRedirects($review, 303, $step);
        }
    }

    public function testTheRoundIsRenamedOnItsOwnStep(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);
        $round = fn (): mixed => $this->database()->fetchOne('SELECT name FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]);
        $page = '/en/new-event/' . $competitionId . '/puzzle';

        $name = $this->browser->request('GET', $page)->filter('input[name="event_wizard_puzzle_form[roundName]"]');
        self::assertSame('', (string) $name->attr('value'));
        $this->browser->submit($this->browser->getCrawler()->selectButton('Finish later')->form(), ['event_wizard_puzzle_form[roundName]' => 'Morning Cup']);
        self::assertSame('Morning Cup', $round());

        // A page opened before the name was asked here keeps it, whoever competes
        $form = $this->browser->request('GET', $page)->selectButton('Finish later')->form();
        self::assertSame('Morning Cup', $form->getValues()['event_wizard_puzzle_form[roundName]'] ?? null);
        $values = $form->getPhpValues();
        self::assertIsArray($values['event_wizard_puzzle_form']);
        unset($values['event_wizard_puzzle_form']['roundName']);
        $values['event_wizard_puzzle_form']['category'] = 'duo';
        $this->browser->request('POST', $page, $values);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('Morning Cup', $round());

        // Emptied: the generated name again
        $this->browser->submit($this->browser->request('GET', $page)->selectButton('Finish later')->form(), ['event_wizard_puzzle_form[roundName]' => '']);
        self::assertNotSame('Morning Cup', $round());
    }

    /**
     * Each card says the title as the link's name, and what follows as its description - and has an example, in every language
     */
    public function testEveryCardIsNamedByItsTitleAndHasAnExample(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $crawler = $this->browser->request('GET', '/' . $locale . '/new-event');
            self::assertResponseIsSuccessful();
            // A missing text would show its key
            self::assertStringNotContainsString('event_wizard', $crawler->filter('.mng')->text());

            foreach (EventWizardEntryChoice::cases() as $way) {
                $id = 'event-wizard-kind-' . $way->value;
                $card = $crawler->filter('a#' . $id);
                self::assertSame($id . '-title', $card->attr('aria-labelledby'));
                self::assertSame($id . '-text', $card->attr('aria-describedby'));
                self::assertNotSame('', $card->filter('#' . $id . '-title')->text());
                self::assertNotSame('', $card->filter('#' . $id . '-text .wz-way-card-example')->text());
            }

            // "Compare them" opens the window that stands in the page, for everybody
            self::assertCount(1, $crawler->filter($crawler->filter('.wz-intro button')->attr('data-bs-target') . '[data-event-wizard-compare]'));
        }
    }

    public function testEveryEntryAnswerGoesToItsPlace(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $organization = '&organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND;

        $this->browser->request('GET', '/en/new-event?kind=one_round' . $organization);
        self::assertSame('/en/new-event/basics?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, $this->ledTo());

        // Several rounds has its wizard path since W5 - how they are played is asked on Structure
        $this->browser->request('GET', '/en/new-event?kind=several_rounds' . $organization);
        self::assertSame('/en/new-event/basics?path=several_rounds&organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, $this->ledTo());

        // The series path (W3)
        $this->browser->request('GET', '/en/new-event?kind=series' . $organization);
        self::assertSame('/en/new-event/series/basics?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, $this->ledTo());

        // "Something else" - the calendar path (no rounds), no longer the classic form
        $this->browser->request('GET', '/en/new-event?kind=other' . $organization);
        self::assertSame('/en/new-event/basics?path=calendar&organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, $this->ledTo());

        // The cards lead to the very same places, without the way round
        $crawler = $this->browser->request('GET', '/en/new-event?' . ltrim($organization, '&'));

        foreach (EventWizardEntryChoice::cases() as $way) {
            $card = (string) $crawler->filter('#event-wizard-kind-' . $way->value)->attr('href');
            $this->browser->request('GET', '/en/new-event?kind=' . $way->value . $organization);
            self::assertSame(self::withoutDraft($card), $this->ledTo(), $way->value);
        }

        // The classic form's "Recurring" (?recurring=1) leads to the series path
        $this->browser->request('GET', '/en/add-event?classic=1&recurring=1');
        self::assertResponseRedirects('/en/new-event/series/basics', 302);
    }

    public function testBasicsCreatesTheDraftWithItsSingleRound(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        $crawler = $this->browser->request('GET', '/en/new-event/basics');
        self::assertResponseIsSuccessful();
        // The player's country (cz) is pre-filled
        self::assertStringContainsString('Czech', $crawler->filter('select[name="event_wizard_basics_form[locationCountryCode]"] option[selected]')->text());

        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzle', 303);
        // A draft e-mails no admin - they hear of it when it is published
        self::assertQueuedEmailCount(0);
        self::assertEmailCount(0);

        $competition = $this->database()->fetchAssociative('SELECT * FROM competition WHERE id = :id', ['id' => $competitionId]);
        self::assertIsArray($competition);
        self::assertTrue($competition['is_draft']);
        self::assertSame('Wizard Cup', $competition['name']);
        self::assertStringStartsWith('2027-06-15', self::text($competition['date_from']));
        self::assertStringStartsWith('2027-06-15', self::text($competition['date_to']));

        $rounds = $this->database()->fetchAllAssociative('SELECT * FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]);
        self::assertCount(1, $rounds);
        self::assertSame('Solo', $rounds[0]['name']);
        self::assertSame(90, $rounds[0]['minutes_limit']);
        self::assertSame('solo', $rounds[0]['category']);
        self::assertSame('Europe/Prague', $rounds[0]['timezone']);
        // 10:00 in Prague in June = 08:00 UTC
        self::assertStringStartsWith('2027-06-15 08:00', self::text($rounds[0]['starts_at']));
        self::assertSame(10, $rounds[0]['reveal_delay_minutes']);
        self::assertNull($rounds[0]['badge_background_color']);
    }

    public function testAUsEventStartsInTheTimeZoneTheOrganiserChoseAndKeepsIt(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        // A one-clock country (cz, the player's): the time zone question stays out of sight
        $crawler = $this->browser->request('GET', '/en/new-event/basics');
        self::assertNotNull($crawler->filter('[data-event-wizard-timezone]')->attr('hidden'));
        $shownFor = explode(' ', (string) $crawler->filter('[data-event-wizard-timezone]')->attr('data-show-values'));
        self::assertContains($this->countryValue('us'), $shownFor);
        self::assertContains($this->countryValue('ca'), $shownFor);
        self::assertNotContains($this->countryValue('cz'), $shownFor);
        self::assertNotContains($this->countryValue('de'), $shownFor);

        // Under the start time: 24-hour format and the zone it is saved in - renamed on the page from the country
        // chosen (its zone) or the zone question while shown (start_time_hint_controller.js); no night alert for 10:00
        $hint = $crawler->filter('[data-controller="start-time-hint"]');
        self::assertCount(1, $hint);
        self::assertSame('24-hour format, Central European Time (Prague)', trim($crawler->filter('[data-start-time-hint-help] .start-time-hint-desk')->text()));
        self::assertSame('field', $crawler->filter('input[name="event_wizard_basics_form[startTime]"]')->attr('data-start-time-hint-target'));
        self::assertSame('#event_wizard_basics_form_timezone', $hint->attr('data-start-time-hint-zone-select-value'));
        self::assertSame('#event_wizard_basics_form_locationCountryCode', $hint->attr('data-start-time-hint-country-select-value'));
        self::assertSame('Europe/Prague', $hint->attr('data-start-time-hint-fallback-zone-value'));
        // An object, never a list: the field's values are 0, 1, 2…, and Stimulus refuses a list for `countryZones: Object` -
        // so decoded without `true`, which would take both
        $countryZones = json_decode((string) $hint->attr('data-start-time-hint-country-zones-value'), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $countryZones);
        $countryZones = get_object_vars($countryZones);
        self::assertSame('Europe/Prague', $countryZones[$this->countryValue('cz')] ?? null);
        self::assertSame('America/New_York', $countryZones[$this->countryValue('us')] ?? null);
        self::assertSame('Europe/Berlin', $countryZones[$this->countryValue('de')] ?? null);
        self::assertNotNull($crawler->filter('[data-start-time-hint-target="alert"]')->attr('hidden'));

        $competitionId = $this->startDraft(['locationCountryCode' => $this->countryValue('us'), 'location' => 'Library, Chicago', 'timezone' => 'America/Chicago']);
        self::assertNotNull($competitionId);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzle', 303);

        $round = $this->database()->fetchAssociative('SELECT * FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]);
        self::assertIsArray($round);
        self::assertSame('America/Chicago', $round['timezone']);
        // 10:00 in Chicago in June (CDT, UTC-5) = 15:00 UTC
        self::assertStringStartsWith('2027-06-15 15:00', self::text($round['starts_at']));

        // Back on Basics: the question is shown, the US zones first, the chosen one selected
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/basics');
        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('[data-event-wizard-timezone]')->attr('hidden'));
        self::assertSame('America/Chicago', $crawler->filter('select[name="event_wizard_basics_form[timezone]"] option[selected]')->attr('value'));
        self::assertContains($crawler->filter('select[name="event_wizard_basics_form[timezone]"] option')->first()->attr('value'), \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, 'US'));
        self::assertSame('24-hour format, Central Time (Chicago)', trim($crawler->filter('[data-start-time-hint-help] .start-time-hint-desk')->text()));

        // Saved again with another name: the zone and the start stay
        $form = $crawler->filter('form[name="event_wizard_basics_form"]')->form();
        $form['event_wizard_basics_form[name]'] = 'Windy City Cup';
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzle', 303);

        $round = $this->database()->fetchAssociative('SELECT * FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]);
        self::assertIsArray($round);
        self::assertSame('America/Chicago', $round['timezone']);
        self::assertStringStartsWith('2027-06-15 15:00', self::text($round['starts_at']));

        // Another of its zones chosen: the round moves to the same wall time there
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/basics');
        $form = $crawler->filter('form[name="event_wizard_basics_form"]')->form();
        $form['event_wizard_basics_form[timezone]'] = 'America/Los_Angeles';
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzle', 303);
        self::assertSame('America/Los_Angeles', $this->dbString('SELECT timezone FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));
        self::assertStringStartsWith('2027-06-15 17:00', $this->dbString('SELECT starts_at FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));
    }

    public function testACountryChangedToOneWithOneClockMovesTheStartToItsZone(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        // Chicago is not the US default: the zone was chosen for the US, it does not stay for an event in Britain
        $competitionId = $this->startDraft(['locationCountryCode' => $this->countryValue('us'), 'location' => 'Library, Chicago', 'timezone' => 'America/Chicago']);
        self::assertNotNull($competitionId);
        $britain = $this->countryValue('gb');

        $form = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/basics')->filter('form[name="event_wizard_basics_form"]')->form();
        $form['event_wizard_basics_form[locationCountryCode]'] = $britain;
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzle', 303);

        self::assertSame('Europe/London', $this->dbString('SELECT timezone FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));
        // 10:00 in London in June (UTC+1), as the note under the start time says it
        self::assertStringStartsWith('2027-06-15 09:00', $this->dbString('SELECT starts_at FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));
    }

    public function testACountryChangedOnThePageAsksTheTimeZoneBack(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $before = $this->dbInt('SELECT COUNT(*) FROM competition');

        // The page was built for cz (Europe/Prague in the hidden select), then the organiser picked the US
        $this->startDraft(['locationCountryCode' => $this->countryValue('us'), 'location' => 'Library, Denver', 'timezone' => 'Europe/Prague', 'startTime' => '02:30']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->dbInt('SELECT COUNT(*) FROM competition'));

        $crawler = $this->browser->getCrawler();
        // A night start shown again: its alert is in the page at once (no blip), named in the zone it would be saved in
        $alert = $crawler->filter('[data-start-time-hint-target="alert"]');
        self::assertNull($alert->attr('hidden'));
        self::assertSame('Starting at 2:30 in the early hours? Times are in 24-hour format and in Eastern Time (New York). For 2:30 PM, enter 14:30.', trim($alert->filter('.start-time-hint-desk')->text()));
        // A phone's own time input shows its own 12/24-hour clock: its wording is in the page too, shown by CSS there
        self::assertSame('Starting at 2:30 AM, in the early hours? Times are in Eastern Time (New York). For an afternoon start, choose 2:30 PM.', trim($alert->filter('.start-time-hint-touch')->text()));
        self::assertSame('Time zone: Eastern Time (New York)', trim($crawler->filter('[data-start-time-hint-help] .start-time-hint-touch')->text()));
        self::assertNull($crawler->filter('[data-event-wizard-timezone]')->attr('hidden'));
        self::assertSelectorTextContains('[data-event-wizard-timezone]', 'Check the time zone');
        // The US default preselected, the US zones first
        self::assertSame('America/New_York', $crawler->filter('select[name="event_wizard_basics_form[timezone]"] option[selected]')->attr('value'));
        self::assertContains($crawler->filter('select[name="event_wizard_basics_form[timezone]"] option')->first()->attr('value'), \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, 'US'));

        $form = $crawler->filter('form[name="event_wizard_basics_form"]')->form();
        $form['event_wizard_basics_form[timezone]'] = 'America/Denver';
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($before + 1, $this->dbInt('SELECT COUNT(*) FROM competition'));
        self::assertSame('America/Denver', $this->dbString("SELECT cr.timezone FROM competition_round cr JOIN competition c ON c.id = cr.competition_id WHERE c.location = 'Library, Denver'"));
    }

    public function testAOneClockCountryIgnoresAZoneLeftInTheHiddenQuestion(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        // Chosen for the US first, then the country changed back to cz: Prague as always
        $competitionId = $this->startDraft(['timezone' => 'America/Chicago']);
        self::assertNotNull($competitionId);
        self::assertSame('Europe/Prague', $this->dbString('SELECT timezone FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));
    }

    public function testASecondSubmitOfTheSamePageCreatesNoSecondDraft(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $before = $this->dbInt('SELECT COUNT(*) FROM competition');

        $crawler = $this->browser->request('GET', '/en/new-event/basics');
        $draftId = (string) $crawler->filter('input[name="event_wizard_basics_form[draftId]"]')->attr('value');
        self::assertTrue(Uuid::isValid($draftId));

        $form = $crawler->filter('form[name="event_wizard_basics_form"]')->form();
        $values = [
            'event_wizard_basics_form[name]' => 'Double Click Cup',
            'event_wizard_basics_form[isOnline]' => '0',
            'event_wizard_basics_form[location]' => 'Library, Brno',
            'event_wizard_basics_form[dateFrom]' => '15.06.2027',
            'event_wizard_basics_form[startTime]' => '',
        ];

        // A refused submit keeps the page's id
        $crawler = $this->browser->submit($form, $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($draftId, $crawler->filter('input[name="event_wizard_basics_form[draftId]"]')->attr('value'));

        $form = $crawler->filter('form[name="event_wizard_basics_form"]')->form();
        $values['event_wizard_basics_form[startTime]'] = '10:00';
        $this->browser->submit($form, $values);
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/puzzle', 303);

        // The same page sent again: the draft of the first submit, nothing new
        $this->browser->submit($form, $values);
        self::assertResponseRedirects('/en/new-event/' . $draftId . '/puzzle', 303);

        self::assertSame($before + 1, $this->dbInt('SELECT COUNT(*) FROM competition'));
        self::assertSame(1, $this->dbInt('SELECT COUNT(*) FROM competition_round WHERE competition_id = :id', ['id' => $draftId]));

        // Another player sending the same id gets a draft of their own
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $this->browser->submit($form, $values);
        self::assertResponseStatusCodeSame(303);
        self::assertStringNotContainsString($draftId, (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertSame($before + 2, $this->dbInt('SELECT COUNT(*) FROM competition'));
    }

    /**
     * The browser's Back and the arrow of the apps lead to the address the event was started at: it shows what was saved,
     * and saving it again changes that draft
     */
    #[TestWith(['one_round', 'puzzle'])]
    #[TestWith(['several_rounds', 'structure'])]
    #[TestWith(['other', 'review'])]
    public function testTheWayBackToTheFirstStepShowsTheDraftAndSavesIt(string $kind, string $nextStep): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $before = $this->dbInt('SELECT COUNT(*) FROM competition');

        $firstStep = (string) $this->browser->request('GET', '/en/new-event')->filter('#event-wizard-kind-' . $kind)->attr('href');
        $crawler = $this->browser->request('GET', $firstStep);
        $form = $crawler->filter('form[name="event_wizard_basics_form"]')->form();
        $form['event_wizard_basics_form[name]'] = 'First Name Cup';
        $form['event_wizard_basics_form[isOnline]'] = '0';
        $form['event_wizard_basics_form[location]'] = 'Library, Brno';
        $form['event_wizard_basics_form[dateFrom]'] = '15.06.2027';

        if ($kind === 'one_round') {
            $form['event_wizard_basics_form[startTime]'] = '10:00';
        }

        if ($kind === 'other') {
            $type = $form['event_wizard_basics_form[eventTypes]'];
            self::assertIsArray($type);
            $convention = $type[1];
            self::assertInstanceOf(ChoiceFormField::class, $convention);
            $convention->tick();
        }

        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        $next = (string) $this->browser->getResponse()->headers->get('Location');
        self::assertStringEndsWith('/' . $nextStep, $next);
        $draftId = explode('/', $next)[3];

        // An old copy of the page the browser kept, with another place on it (and another start): it is saved into the draft
        $form['event_wizard_basics_form[location]'] = 'Town Hall, Brno';

        if ($kind === 'one_round') {
            $form['event_wizard_basics_form[startTime]'] = '11:30';
        }

        $this->browser->submit($form);
        self::assertResponseRedirects($next, 303);
        self::assertSame($before + 1, $this->dbInt('SELECT COUNT(*) FROM competition'));
        self::assertSame('Town Hall, Brno', $this->database()->fetchOne('SELECT location FROM competition WHERE id = :id', ['id' => $draftId]));
        self::assertSame($kind === 'one_round' ? 1 : 0, $this->dbInt('SELECT COUNT(*) FROM competition_round WHERE competition_id = :id', ['id' => $draftId]));

        // Back: no redirect (the apps would change screens), the draft with its values, on the draft's own address
        $crawler = $this->browser->request('GET', $firstStep);
        self::assertResponseStatusCodeSame(200);
        $form = $crawler->filter('form[name="event_wizard_basics_form"]')->form();
        self::assertSame('First Name Cup', $crawler->filter('input[name="event_wizard_basics_form[name]"]')->attr('value'));

        if ($kind === 'one_round') {
            self::assertSame('11:30', $crawler->filter('input[name="event_wizard_basics_form[startTime]"]')->attr('value'));
        }

        self::assertSame(str_replace('/' . $nextStep, '/basics', $next), parse_url($form->getUri(), PHP_URL_PATH));

        $form['event_wizard_basics_form[name]'] = 'Second Name Cup';
        $this->browser->submit($form);
        self::assertResponseRedirects($next, 303);

        self::assertSame($before + 1, $this->dbInt('SELECT COUNT(*) FROM competition'));
        self::assertSame(1, $this->dbInt("SELECT COUNT(*) FROM competition WHERE name = 'Second Name Cup'"));

        // Somebody else at the same address starts an event of their own
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $crawler = $this->browser->request('GET', $firstStep);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('', (string) $crawler->filter('input[name="event_wizard_basics_form[name]"]')->attr('value'));
    }

    /**
     * The same card of the chooser opened in two tabs: both pages carry one id, each is an event of its own
     */
    public function testTwoEventsTypedInTwoTabsAreBothKept(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $before = $this->dbInt('SELECT COUNT(*) FROM competition');

        $firstStep = (string) $this->browser->request('GET', '/en/new-event')->filter('#event-wizard-kind-one_round')->attr('href');
        $form = $this->browser->request('GET', $firstStep)->filter('form[name="event_wizard_basics_form"]')->form();

        foreach (['Morning Cup', 'Evening Cup'] as $name) {
            $this->browser->submit($form, [
                'event_wizard_basics_form[name]' => $name,
                'event_wizard_basics_form[isOnline]' => '0',
                'event_wizard_basics_form[location]' => 'Library, Brno',
                'event_wizard_basics_form[dateFrom]' => '15.06.2027',
                'event_wizard_basics_form[startTime]' => '10:00',
            ]);
            self::assertResponseStatusCodeSame(303);
        }

        self::assertSame($before + 2, $this->dbInt('SELECT COUNT(*) FROM competition'));
        self::assertSame(2, $this->dbInt("SELECT COUNT(*) FROM competition WHERE name IN ('Morning Cup', 'Evening Cup')"));
    }

    public function testADraftWithoutARoundGetsOneOnlyOnce(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);
        $this->database()->executeStatement('DELETE FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/basics');
        $form = $crawler->filter('form[name="event_wizard_basics_form"]')->form();
        // No start time on the several-rounds path: every round's start is typed on Structure
        self::assertFalse($form->has('event_wizard_basics_form[startTime]'));

        // Since W5 a draft without any round is on the several-rounds path (EventWizardPath::of()): Basics creates no
        // round and goes on to Structure - sent twice, still none (the one-round path's "the round exists once" stays
        // checked under the lock in SaveEventWizardBasicsHandler)
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/structure', 303);
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/structure', 303);

        self::assertSame(0, $this->dbInt('SELECT COUNT(*) FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));
    }

    public function testSavingOtherFieldsLeavesARoundMovedOnTheRoundsPageWhereItIs(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        // Moved to the next day on the rounds page
        $this->database()->executeStatement("UPDATE competition_round SET starts_at = '2027-06-16 13:00:00' WHERE competition_id = :id", ['id' => $competitionId]);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/basics');
        $form = $crawler->filter('form[name="event_wizard_basics_form"]')->form();
        $form['event_wizard_basics_form[name]'] = 'Wizard Cup Renamed';
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzle', 303);

        self::assertSame('Wizard Cup Renamed', $this->database()->fetchOne('SELECT name FROM competition WHERE id = :id', ['id' => $competitionId]));
        self::assertStringStartsWith('2027-06-16 13:00', $this->dbString('SELECT starts_at FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));
    }

    public function testBasicsRefusesAMissingStartTimeWith422(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        $before = $this->dbInt('SELECT COUNT(*) FROM competition');
        $this->startDraft(['startTime' => '', 'location' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->dbInt('SELECT COUNT(*) FROM competition'));
    }

    public function testComingBackToBasicsMovesTheRoundsStart(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/basics');
        self::assertResponseIsSuccessful();
        self::assertSame('10:00', $crawler->filter('input[name="event_wizard_basics_form[startTime]"]')->attr('value'));

        $form = $crawler->filter('form[name="event_wizard_basics_form"]')->form();
        $form['event_wizard_basics_form[startTime]'] = '13:30';
        $form['event_wizard_basics_form[dateFrom]'] = '16.06.2027';
        $multiDay = $form['event_wizard_basics_form[multiDay]'];
        self::assertInstanceOf(ChoiceFormField::class, $multiDay);
        $multiDay->tick();
        $form['event_wizard_basics_form[dateTo]'] = '17.06.2027';
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzle', 303);

        $round = $this->database()->fetchAssociative('SELECT * FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]);
        self::assertIsArray($round);
        self::assertStringStartsWith('2027-06-16 11:30', self::text($round['starts_at']));
        self::assertSame('Solo', $round['name']);
        self::assertStringStartsWith('2027-06-17', $this->dbString('SELECT date_to FROM competition WHERE id = :id', ['id' => $competitionId]));
    }

    public function testARoundOfWhichOnlyTheDayIsKnownAsksForItsTime(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);
        $this->database()->executeStatement("UPDATE competition_round SET start_time_known = false, starts_at = '2027-06-15 10:00:00' WHERE competition_id = :id", ['id' => $competitionId]);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/basics');
        $field = 'event_wizard_basics_form[startTime]';
        self::assertNull($crawler->filter('input[name="' . $field . '"]')->attr('value'));

        // Noon typed is noon known
        $this->browser->submit($crawler->filter('form[name="event_wizard_basics_form"]')->form(), [$field => '12:00']);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzle', 303);
        self::assertTrue($this->database()->fetchOne('SELECT start_time_known FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));
    }

    public function testPuzzleStepAddsASecretCatalogueQuizzleRevealedAtTheStopwatchStartForTheToolkit(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="event_wizard_puzzle_form[revealMode]"][value="stopwatch"]');
        // No format question before the round has a puzzle
        self::assertSelectorNotExists('[data-event-wizard-format]');

        // The round's optional stopwatch reveal delay sits under the choice - 0 until set
        self::assertSame('0', $crawler->filter('[data-stopwatch-reveal-delay] input[name="event_wizard_puzzle_form[stopwatchRevealDelayMinutes]"]')->attr('value'));

        $this->submitPuzzle($crawler, [
            'minutesLimit' => '60',
            'hideUntilRoundStarts' => true,
            'revealMode' => 'stopwatch',
            'stopwatchRevealDelayMinutes' => '7',
        ]);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/extras', 303);
        self::assertSame(7, $this->dbInt('SELECT stopwatch_reveal_delay_minutes FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));

        $roundPuzzle = $this->database()->fetchAssociative(
            'SELECT crp.* FROM competition_round_puzzle crp JOIN competition_round cr ON cr.id = crp.round_id WHERE cr.competition_id = :id',
            ['id' => $competitionId],
        );
        self::assertIsArray($roundPuzzle);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $roundPuzzle['puzzle_id']);
        self::assertTrue($roundPuzzle['hide_until_round_starts']);
        self::assertSame('stopwatch', $roundPuzzle['reveal_mode']);
        self::assertNull($roundPuzzle['reveal_at']);
        self::assertSame(60, $this->dbInt('SELECT minutes_limit FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));

        // Review names every inferred value, the secret's reveal included
        $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-event-wizard-review-puzzles]', 'revealed 7 min after you start the stopwatch');
        self::assertSelectorTextContains('[data-event-wizard-review-round]', 'Solo');
        self::assertSelectorTextContains('[data-event-wizard-review-round]', 'Czechia Time');
    }

    public function testEveryOrganiserIsOfferedTheStopwatchReveal(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="event_wizard_puzzle_form[revealMode]"][value="stopwatch"]');
        self::assertSelectorExists('input[name="event_wizard_puzzle_form[revealMode]"][value="manual"]');

        // A secret puzzle with the automatic reveal - the round's own moment
        $this->submitPuzzle($crawler, ['hideUntilRoundStarts' => true]);
        self::assertResponseRedirects();
        self::assertSame('automatic', $this->database()->fetchOne(
            'SELECT crp.reveal_mode FROM competition_round_puzzle crp JOIN competition_round cr ON cr.id = crp.round_id WHERE cr.competition_id = :id',
            ['id' => $competitionId],
        ));
    }

    public function testAMovedAutomaticRevealRefusesTheSecretPuzzle(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        // The round moved after the page was loaded (another tab)
        $this->database()->executeStatement("UPDATE competition_round SET starts_at = starts_at + interval '1 hour' WHERE competition_id = :id", ['id' => $competitionId]);

        $this->submitPuzzle($crawler, ['hideUntilRoundStarts' => true]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->roundPuzzlesCount($competitionId));
    }

    public function testDecideLaterSavesTheRoundWithoutAPuzzleAndResumesThere(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        $this->submitPuzzle($crawler, ['brand' => '', 'puzzle' => '', 'category' => 'duo']);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/extras', 303);

        $round = $this->database()->fetchAssociative('SELECT * FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]);
        self::assertIsArray($round);
        self::assertSame('duo', $round['category']);
        // The generated name follows the category
        self::assertSame('Pairs', $round['name']);
        self::assertSame(0, $this->roundPuzzlesCount($competitionId));

        // Resuming goes back to the puzzle, the step not done yet
        $this->browser->request('GET', '/en/new-event/' . $competitionId);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzle');

        $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertSelectorTextContains('[data-event-wizard-review-puzzles]', 'Decided later');
    }

    public function testARefusedPuzzleLeavesNoHalfWrittenRound(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        $this->submitPuzzle($crawler, ['another' => true]);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzle', 303);

        // The same puzzle again in the same category: refused with a form error - and the time limit typed with it is
        // not saved either (one transaction)
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        self::assertSelectorExists('[data-event-wizard-round-puzzles]');
        $this->submitPuzzle($crawler, ['minutesLimit' => '45']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'already');

        self::assertSame(1, $this->roundPuzzlesCount($competitionId));
        self::assertSame(90, $this->dbInt('SELECT minutes_limit FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));
    }

    public function testANewPuzzleIsAskedForItsPieces(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        // Never a puzzle with 0 pieces in the catalogue - the grid of several rounds asks the same
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        $this->submitPuzzle($crawler, ['brand' => 'Cedar Hill Puzzles', 'puzzle' => 'A Quiet Harbour']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-time-form-autocomplete-target="newPuzzle"]', 'Enter how many pieces it has.');
        self::assertSame(0, $this->roundPuzzlesCount($competitionId));
    }

    public function testPickKOfNWritesThePuzzlesFirstAndRefusesAWrongKAtomically(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        $this->submitPuzzle($crawler, ['another' => true]);

        // K = 3 of 2 puzzles: refused, the second puzzle is not added
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        self::assertSelectorExists('[data-event-wizard-format]');
        $this->submitPuzzle($crawler, ['puzzle' => PuzzleFixture::PUZZLE_500_02, 'puzzleFormat' => 'pick', 'puzzlesToSolve' => '3']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->roundPuzzlesCount($competitionId));

        // K = 1 of 2: both written, then the format
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        $this->submitPuzzle($crawler, ['puzzle' => PuzzleFixture::PUZZLE_500_02, 'puzzleFormat' => 'pick', 'puzzlesToSolve' => '1']);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/extras', 303);
        self::assertSame(2, $this->roundPuzzlesCount($competitionId));

        $round = $this->database()->fetchAssociative('SELECT puzzle_format, puzzles_to_solve FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]);
        self::assertSame(['puzzle_format' => 'pick', 'puzzles_to_solve' => 1], $round);
        // "Solve all": a third puzzle added on the same submit counts - K = 3, nobody types it; read back as "Solve all"
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        self::assertSame('pick', $crawler->filter('input[name="event_wizard_puzzle_form[puzzleFormat]"][checked]')->attr('value'));
        $this->submitPuzzle($crawler, ['puzzle' => PuzzleFixture::PUZZLE_500_03, 'puzzleFormat' => 'all']);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/extras', 303);
        $round = $this->database()->fetchAssociative('SELECT puzzle_format, puzzles_to_solve FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]);
        self::assertSame(['puzzle_format' => 'pick', 'puzzles_to_solve' => 3], $round);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        self::assertSame('all', $crawler->filter('input[name="event_wizard_puzzle_form[puzzleFormat]"][checked]')->attr('value'));

        $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertSelectorTextContains('body', 'Solve all 3 (order recorded)');
    }

    public function testEveryOrganiserIsOfferedThePuzzleFormat(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        $this->submitPuzzle($crawler, ['another' => true]);
        $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        self::assertSelectorExists('[data-event-wizard-format]');
    }

    public function testAnotherPlayerCannotOpenTheDraftsSteps(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        foreach (['basics', 'puzzle', 'extras', 'review'] as $step) {
            $this->browser->request('GET', '/en/new-event/' . $competitionId . '/' . $step);
            self::assertResponseStatusCodeSame(403, $step);
        }

        $this->browser->request('POST', '/en/new-event/' . $competitionId . '/review', ['action' => 'publish']);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->database()->fetchOne('SELECT is_draft FROM competition WHERE id = :id', ['id' => $competitionId]));
    }

    public function testReviewPublishesAndSaysWhatIsMissing(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $competitionId = $this->startDraft(organizationId: OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertNotNull($competitionId);

        // Under the approved organization: zone of its country (us), public at once
        self::assertSame('America/New_York', $this->database()->fetchOne('SELECT timezone FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]));
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertSelectorTextContains('[data-event-wizard-approval]', 'as soon as you publish');

        $this->browser->submit($crawler->selectButton('Publish')->form());
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/done', 303);
        self::assertFalse($this->database()->fetchOne('SELECT is_draft FROM competition WHERE id = :id', ['id' => $competitionId]));

        // "All set": who sees it, the puzzle still missing, and its public page to share
        $crawler = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-wizard-done-status]', 'everyone can see it now');
        self::assertSame(['puzzles', 'share'], $crawler->filter('[data-wizard-done-thing]')->extract(['data-wizard-done-thing']));
        self::assertStringStartsWith('http://localhost/en/events/', (string) $crawler->filter('[data-wizard-done-thing="share"] button')->attr('data-share-link-url-value'));
        self::assertCount(1, $crawler->filter('[data-wizard-done] .btn-primary'));

        // A published event's wizard pages lead to its edit page, the address it was started at too
        $this->browser->request('GET', '/en/new-event/basics?draft=' . $competitionId);
        self::assertResponseRedirects('/en/manage-event/' . $competitionId, 302);

        foreach (['basics', 'puzzle', 'extras', 'review'] as $step) {
            $this->browser->request('GET', '/en/new-event/' . $competitionId . '/' . $step);
            self::assertResponseRedirects('/en/manage-event/' . $competitionId, 302, $step);
        }
    }

    public function testPublishingAPendingEventTellsTheAdmins(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        $this->browser->submit($crawler->selectButton('Publish')->form());
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/done', 303);
        self::assertQueuedEmailCount(1);
        self::assertFalse($this->database()->fetchOne('SELECT is_draft FROM competition WHERE id = :id', ['id' => $competitionId]));
    }

    /**
     * creation-wizard.md "Your series first": who runs a series gets it before the question, a new organiser the question alone
     */
    public function testAnOrganiserOfSeriesIsOfferedTheirNextDatesFirst(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/new-event');
        self::assertResponseIsSuccessful();

        $series = $crawler->filter('[data-your-series]')->extract(['data-your-series']);
        self::assertContains(OrganizationFixture::SERIES_LANTERN_NIGHTS, $series);
        self::assertNotContains(CompetitionSeriesFixture::SERIES_EJJ, $series);
        self::assertSame(
            '/en/new-event/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS . '/next-dates',
            $crawler->filter('[data-your-series="' . OrganizationFixture::SERIES_LANTERN_NIGHTS . '"]')->attr('href'),
        );
        // The same two groups for everybody; below one's own series the card's name says that it is a new one
        self::assertCount(2, $crawler->filter('[data-event-wizard-kinds]'));
        self::assertSame('A new regular series', $crawler->filter('#event-wizard-kind-series-title')->text());

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', '/en/new-event');
        self::assertCount(0, $crawler->filter('[data-event-wizard-your-series]'));
        self::assertCount(2, $crawler->filter('[data-event-wizard-kinds]'));
        self::assertSame('A regular series', $crawler->filter('#event-wizard-kind-series-title')->text());
    }

    public function testReviewPutsTheEventIntoASeriesWhenAsked(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);
        $path = '/en/new-event/' . $competitionId . '/review';

        // Answered "No" on Basics: not asked again
        $crawler = $this->browser->request('GET', $path);
        self::assertCount(0, $crawler->filter('[name="series"]'));

        // That answer is gone with the session: asked here, nothing chosen for the organiser
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->getCookieJar()->clear();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', $path);
        self::assertCount(1, $crawler->filter('select[name="series"]'));
        self::assertCount(0, $crawler->filter('select[name="series"] option[selected]'));
        $form = $crawler->selectButton('Publish')->form();

        // Somebody else's series is no answer
        $values = $form->getPhpValues();
        $this->browser->request('POST', $path, ['series' => CompetitionSeriesFixture::SERIES_EJJ, 'action' => 'publish'] + $values);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->database()->fetchOne('SELECT series_id FROM competition WHERE id = :id', ['id' => $competitionId]));

        $this->browser->submit($form, ['series' => OrganizationFixture::SERIES_LANTERN_NIGHTS]);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/done', 303);
        self::assertQueuedEmailCount(0);
        self::assertSame(
            ['series_id' => OrganizationFixture::SERIES_LANTERN_NIGHTS, 'is_draft' => false],
            $this->database()->fetchAssociative('SELECT series_id::text, is_draft FROM competition WHERE id = :id', ['id' => $competitionId]),
        );
    }

    public function testKeepAsDraftInASeriesStaysADraft(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        // Chosen on Basics, said on Review, done at its end
        $competitionId = $this->startDraft(['partOfSeries' => OrganizationFixture::SERIES_LANTERN_NIGHTS]);
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertSelectorExists('[data-event-wizard-review-into-series]');
        self::assertCount(0, $crawler->filter('select[name="series"]'));
        $this->browser->submit($crawler->selectButton('Keep as draft')->form());
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/done', 303);
        self::assertSame(OrganizationFixture::SERIES_LANTERN_NIGHTS, $this->database()->fetchOne('SELECT series_id::text FROM competition WHERE id = :id', ['id' => $competitionId]));
        $crawler = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-wizard-done-status]', 'Saved as a draft');
        self::assertStringContainsString('/en/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG . '/', (string) $crawler->filter('[data-wizard-done-open]')->attr('href'));
        self::assertTrue($this->database()->fetchOne('SELECT is_draft FROM competition WHERE id = :id', ['id' => $competitionId]));
    }

    public function testKeepAsDraftEndsOnAllSetAndFinishLaterOnTheDraftsPage(): void
    {
        $this->browser = $this->newClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft();
        self::assertNotNull($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertSelectorTextContains('[data-event-wizard-approval]', 'An admin checks it first');
        $this->browser->submit($crawler->selectButton('Keep as draft')->form());
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/done', 303);
        $draftPage = (string) $this->browser->followRedirect()->filter('[data-wizard-done-open]')->attr('href');
        self::assertSelectorExists('[data-wizard-done-thing="publish"] a[href$="/review"]');
        self::assertStringContainsString('/en/events/', $draftPage);
        self::assertTrue($this->database()->fetchOne('SELECT is_draft FROM competition WHERE id = :id', ['id' => $competitionId]));

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzle');
        $this->browser->submit($crawler->selectButton('Finish later')->form());
        self::assertResponseRedirects($draftPage, 303);

        // An expired page: refused, nothing published
        $this->browser->request('POST', '/en/new-event/' . $competitionId . '/review', ['action' => 'publish', '_token' => 'nope']);
        self::assertResponseStatusCodeSame(422);
        self::assertTrue($this->database()->fetchOne('SELECT is_draft FROM competition WHERE id = :id', ['id' => $competitionId]));
    }

    /**
     * Where the last answer led - without the id a first step carries for its draft, which has to be there
     */
    private function ledTo(): string
    {
        self::assertResponseStatusCodeSame(302);

        return self::withoutDraft((string) $this->browser->getResponse()->headers->get('Location'));
    }

    private static function withoutDraft(string $address): string
    {
        $without = (string) preg_replace('/[?&]draft=[0-9a-f-]{36}$/', '', $address);
        self::assertSame(str_contains($address, '/basics') && str_contains($address, '/new-event/'), $without !== $address, $address);

        return $without;
    }

    /**
     * Basics of a new one-round event, submitted - the new event's id, null when nothing was created.
     *
     * @param array<string, string> $overrides
     */
    private function startDraft(array $overrides = [], null|string $organizationId = null): null|string
    {
        $before = $this->competitionIds();

        $crawler = $this->browser->request('GET', '/en/new-event/basics' . ($organizationId !== null ? '?organization=' . $organizationId : ''));

        if ($this->browser->getResponse()->getStatusCode() !== 200) {
            return null;
        }

        $values = [];
        foreach (
            [
            'name' => 'Wizard Cup',
            'isOnline' => '0',
            'location' => 'Library, Brno',
            'dateFrom' => '15.06.2027',
            'startTime' => '10:00',
            ...$overrides,
            ] as $field => $value
        ) {
            $values['event_wizard_basics_form[' . $field . ']'] = $value;
        }

        $this->browser->submit($crawler->filter('form[name="event_wizard_basics_form"]')->form(), $values);

        $created = array_values(array_diff($this->competitionIds(), $before));

        return $created[0] ?? null;
    }

    /**
     * The country field's value of a country (its values are not the codes - the choices are grouped)
     */
    private function countryValue(string $code): string
    {
        $crawler = $this->browser->request('GET', '/en/new-event/basics');

        return (string) $crawler->filter('select[name="event_wizard_basics_form[locationCountryCode]"] option[data-icon="fi fi-' . $code . '"]')->first()->attr('value');
    }

    /**
     * @param array<string, string|bool> $overrides `another` => true presses "Save & add another puzzle"
     */
    private function submitPuzzle(Crawler $crawler, array $overrides = []): void
    {
        $another = ($overrides['another'] ?? false) === true;
        unset($overrides['another']);

        $form = $another
            ? $crawler->selectButton('Save & add another puzzle')->form()
            : $crawler->filter('form[name="event_wizard_puzzle_form"]')->form();

        foreach (
            [
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => PuzzleFixture::PUZZLE_500_01,
            ...$overrides,
            ] as $field => $value
        ) {
            $name = 'event_wizard_puzzle_form[' . $field . ']';

            if (is_bool($value)) {
                $field = $form[$name];
                self::assertInstanceOf(ChoiceFormField::class, $field);
                $value ? $field->tick() : $field->untick();
            } else {
                $form[$name] = $value;
            }
        }

        $this->browser->submit($form);
    }

    private function roundPuzzlesCount(string $competitionId): int
    {
        return $this->dbInt(
            'SELECT COUNT(*) FROM competition_round_puzzle crp JOIN competition_round cr ON cr.id = crp.round_id WHERE cr.competition_id = :id',
            ['id' => $competitionId],
        );
    }

    /**
     * A fresh kernel
     */
    private function newClient(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return self::createClient();
    }

    /**
     * @return list<string>
     */
    private function competitionIds(): array
    {
        return array_map(self::text(...), $this->database()->fetchFirstColumn('SELECT id FROM competition'));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function dbInt(string $query, array $parameters = []): int
    {
        $value = $this->database()->fetchOne($query, $parameters);

        return is_numeric($value) ? (int) $value : -1;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function dbString(string $query, array $parameters = []): string
    {
        return self::text($this->database()->fetchOne($query, $parameters));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
