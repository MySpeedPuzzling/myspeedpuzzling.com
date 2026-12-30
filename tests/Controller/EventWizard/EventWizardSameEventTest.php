<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\EventWizard;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Is it one of these?" under the day of a new event (creation-wizard.md "The same event twice"): what is asked for in the
 * database, what each answer leads to and that nothing but a found event answers. Which names fit: SameEventRuleTest; what the
 * page does with it: SameEventScriptTest; drafts of others: DraftCanaryTest.
 */
final class EventWizardSameEventTest extends WebTestCase
{
    private const string EVENT = OrganizationFixture::COMPETITION_RIVERBEND_OPEN;
    private const string EVENT_NAME = 'Hedgehog Lantern Open';
    private const string SERIES = OrganizationFixture::SERIES_RIVERBEND_VIRTUAL;
    private const string DRAFT = OrganizationFixture::COMPETITION_DRAFT_NIGHT;
    // Runs the draft
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;

    private KernelBrowser $browser;

    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement(
            "UPDATE competition SET name = :name, date_from = '2027-05-15', date_to = '2027-05-16', location = 'Fernwood', location_country_code = 'cz', is_online = false WHERE id = :id",
            ['name' => self::EVENT_NAME, 'id' => self::EVENT],
        );
    }

    public function testTheBasicsPageAsksItsOwnAddressAndAnswersNothingByItself(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $form = $this->browser->request('GET', '/en/new-event/basics')->filter('form[name="event_wizard_basics_form"]');
        $place = $form->filter('[data-controller="same-event"]');

        self::assertSame('/en/new-event/same', $place->attr('data-same-event-url-value'));
        self::assertSame('', trim($place->html()), 'An empty answer takes no room.');
        self::assertNotSame('', $place->attr('data-same-event-draft-value'));

        // The fields the script reads by their names (same_event_controller.js; the day as the server reads it)
        foreach (['name', 'location', 'locationCountryCode', 'dateFrom'] as $field) {
            self::assertCount(1, $form->filter('[name$="[' . $field . ']"]'), $field);
        }

        self::assertSame(['0', '1'], $form->filter('input[type="radio"][name$="[isOnline]"]')->extract(['value']));
    }

    public function testAnEventNearTheDayInItsCountryIsFoundWithItsPage(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $country = $this->countryValue('cz');

        // Three days before its first day, on its last one and three days after the first
        foreach (['12.05.2027', '16.05.2027', '18.05.2027'] as $day) {
            $this->ask(['day' => $day, 'country' => $country]);
            self::assertSelectorExists('[data-same-event="' . self::EVENT . '"]', $day);
        }

        self::assertSelectorTextContains('[data-event-wizard-same]', 'Is it one of these?');
        self::assertSelectorTextContains('[data-same-event]', self::EVENT_NAME);
        self::assertSelectorTextContains('[data-same-event]', 'Fernwood');
        $link = $this->browser->getCrawler()->filter('[data-same-event-action="open"]');
        self::assertSame('/en/events/' . OrganizationFixture::COMPETITION_RIVERBEND_OPEN_SLUG, $link->attr('href'));
        self::assertSame('_blank', $link->attr('target'), 'The half filled form stays.');
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));

        // Four days away, another country, online, a day that is none, no name, no country: nothing
        foreach (
            [
            ['day' => '11.05.2027', 'country' => $country],
            ['day' => '19.05.2027', 'country' => $country],
            ['day' => '15.05.2026', 'country' => $country],
            ['country' => $this->countryValue('de')],
            ['online' => '1'],
            ['day' => '31.02.2027', 'country' => $country],
            ['day' => '', 'country' => $country],
            ['name' => ' ', 'country' => $country],
            ['country' => ''],
            ] as $question
        ) {
            $this->ask($question);
            self::assertResponseStatusCodeSame(204, (string) json_encode($question));
        }

        // Its first day counts, not the weeks it lasts
        $this->database->executeStatement("UPDATE competition SET date_to = '2027-07-15' WHERE id = :id", ['id' => self::EVENT]);
        $this->ask(['day' => '20.05.2027', 'country' => $country]);
        self::assertResponseStatusCodeSame(204);

        // A rejected one is no event
        $this->database->executeStatement('UPDATE competition SET rejected_at = approved_at WHERE id = :id', ['id' => self::EVENT]);
        $this->ask(['country' => $country]);
        self::assertResponseStatusCodeSame(204);
    }

    public function testASeriesWithoutADateIsFoundUntilItHasOne(): void
    {
        $this->database->executeStatement("UPDATE competition_series SET name = 'Hedgehog Championship 2027', location_country_code = NULL WHERE id = :id", ['id' => self::SERIES]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $question = ['name' => 'Hedgehog Championship', 'day' => '01.10.2027', 'country' => $this->countryValue('de')];

        $this->ask($question);
        self::assertResponseStatusCodeSame(204, 'It has dates: the day decides.');

        $this->database->executeStatement('UPDATE competition SET date_from = NULL, date_to = NULL WHERE series_id = :id', ['id' => self::SERIES]);
        $this->ask($question);
        self::assertSelectorTextContains('[data-same-event="' . self::SERIES . '"]', 'no date yet');
        self::assertSame('/en/series/' . OrganizationFixture::SERIES_RIVERBEND_VIRTUAL_SLUG, $this->browser->getCrawler()->filter('[data-same-event-action="open"]')->attr('href'));

        $this->database->executeStatement("UPDATE competition_series SET location_country_code = 'cz' WHERE id = :id", ['id' => self::SERIES]);
        $this->ask($question);
        self::assertResponseStatusCodeSame(204, 'Another country.');

        // Who may edit it adds the date
        $this->database->executeStatement('UPDATE competition_series SET location_country_code = NULL, added_by_player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_REGULAR, 'id' => self::SERIES]);
        $this->ask($question);
        self::assertSame('/en/new-event/series/' . self::SERIES . '/next-dates', $this->browser->getCrawler()->filter('[data-same-event-action="add_date"]')->attr('href'));
        self::assertMatchesRegularExpression('/^Add a date: \S/', $this->browser->getCrawler()->filter('[data-same-event-action="add_date"]')->text(), 'each link says whose it is');
    }

    public function testOnesOwnDraftIsFoundButNeverTheOneBeingFilledIn(): void
    {
        $this->database->executeStatement("UPDATE competition SET date_from = '2027-05-15', date_to = '2027-05-15', is_online = true WHERE id = :id", ['id' => self::DRAFT]);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $question = ['name' => OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, 'online' => '1'];

        $this->ask($question);
        self::assertSelectorTextContains('[data-same-event="' . self::DRAFT . '"]', 'Not public yet');

        $this->ask([...$question, 'draft' => self::DRAFT]);
        self::assertResponseStatusCodeSame(204);
    }

    public function testNobodySignedInGetsNothing(): void
    {
        $this->ask(['online' => '1']);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @param array<string, string> $question
     */
    private function ask(array $question): void
    {
        $this->browser->request('GET', '/en/new-event/same?' . http_build_query([...['name' => self::EVENT_NAME, 'day' => '15.05.2027', 'online' => '0'], ...$question]));
    }

    /**
     * The country field's value as the page has it - not the code
     */
    private function countryValue(string $code): string
    {
        $names = ['cz' => 'Czech', 'de' => 'Germany'];
        $option = $this->browser->request('GET', '/en/new-event/basics')->filter('select[name$="[locationCountryCode]"] option')->reduce(
            static fn ($option): bool => str_contains($option->text(), $names[$code]),
        );

        return (string) $option->first()->attr('value');
    }
}
