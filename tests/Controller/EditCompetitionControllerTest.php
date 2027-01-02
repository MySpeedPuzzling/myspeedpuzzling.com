<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UploadsCompetitionLogos;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\FileFormField;

final class EditCompetitionControllerTest extends WebTestCase
{
    use UploadsCompetitionLogos;

    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_UNAPPROVED);

        $this->assertResponseRedirects();
    }

    public function testMaintainerCanAccessPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_UNAPPROVED);

        $this->assertResponseIsSuccessful();
    }

    /**
     * The star says what the save refuses empty: the place and the days of an event in person, not those of an online one.
     */
    public function testAStarStandsOnWhatTheSaveRefusesEmpty(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach ([CompetitionFixture::COMPETITION_UNAPPROVED => true, CompetitionFixture::COMPETITION_RECURRING_ONLINE => false] as $event => $inPerson) {
            $form = $browser->request('GET', '/en/edit-event/' . $event)->filter('form[name="competition_form"]');
            self::assertStringContainsString('Please fill in', $form->filter('.field-legend')->text());

            foreach (['name' => true, 'location' => true, 'slug' => true, 'dateFrom' => $inPerson, 'dateTo' => $inPerson, 'link' => false] as $field => $needed) {
                self::assertCount($needed ? 1 : 0, $form->filter('label.required[for="competition_form_' . $field . '"] .field-star'), $event . ' ' . $field);
            }

            // The logo's field: a phone has nothing to drop. An online event's organiser keeps the old words until 28 February 2027
            $logo = $form->filter('.logo-field .file-drop-area');
            self::assertSame($inPerson ? 'Take a photo or pick one from your device' : null, $logo->filter('.file-drop-message')->attr('data-touch-words'), $event);
            self::assertCount($inPerson ? 2 : 0, $logo->filter('.drop-words-touch'), $event);
            self::assertStringStartsWith('Drag and drop a file here to upload', $logo->filter('.file-drop-message')->text(), $event);
            self::assertStringStartsWith('Or select a file', $logo->filter('.file-drop-btn')->text(), $event);
            // A picked photo is read at once in both (assets/photo_drop_area.js), only the note is new
            self::assertNotNull($logo->attr('data-photo-read'), $event);
            self::assertSame($inPerson, $logo->attr('data-photo-unreadable-text') !== null, $event);

            // Both marks are there: competition_form_controller.js turns the class when the answer changes
            self::assertCount(1, $form->filter('label[data-competition-form-target="dateLabel"][for="competition_form_dateTo"] .field-optional'));
        }
    }

    public function testNonMaintainerDenied(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_WJPC_2024);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testMaintainerCanSubmitForm(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $this->assertResponseIsSuccessful();

        $browser->submitForm('Save changes', [
            'competition_form[name]' => 'Updated Puzzle Event',
            'competition_form[location]' => 'Berlin',
        ]);

        $this->assertResponseRedirects();
        $browser->followRedirect();
        $this->assertResponseIsSuccessful();
    }

    public function testMaintainerCanSubmitWithoutMaintainers(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $this->assertResponseIsSuccessful();

        $browser->submitForm('Save changes', [
            'competition_form[name]' => 'Event Without Maintainers',
            'competition_form[maintainers]' => '',
        ]);

        $this->assertResponseRedirects();
        $browser->followRedirect();
        $this->assertResponseIsSuccessful();
    }

    /**
     * Every edition of an online series is an online event - saving its form used to wipe the edition's dates.
     */
    public function testSavingAnEditionOfAnOnlineSeriesKeepsItsDates(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $before = self::competitionRow(CompetitionSeriesFixture::EDITION_EJJ_69);
        self::assertNotNull($before['date_from']);
        self::assertNotNull($before['date_to']);

        $browser->request('GET', '/en/edit-event/' . CompetitionSeriesFixture::EDITION_EJJ_69);
        $this->assertResponseIsSuccessful();

        $browser->submitForm('Save changes', [
            'competition_form[name]' => 'EJJ #69 — May 2026 (updated)',
        ]);

        $this->assertResponseRedirects();
        $after = self::competitionRow(CompetitionSeriesFixture::EDITION_EJJ_69);
        self::assertSame('EJJ #69 — May 2026 (updated)', $after['name']);
        self::assertTrue($after['is_online']);
        self::assertSame(self::day($before['date_from']), self::day($after['date_from']));
        self::assertSame(self::day($before['date_to']), self::day($after['date_to']));
    }

    public function testNewDatesOfAnEditionOfAnOnlineSeriesAreStored(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/edit-event/' . CompetitionSeriesFixture::EDITION_EJJ_69);
        $browser->submitForm('Save changes', [
            'competition_form[dateFrom]' => '14.11.2026',
            'competition_form[dateTo]' => '15.11.2026',
        ]);

        $this->assertResponseRedirects();
        $after = self::competitionRow(CompetitionSeriesFixture::EDITION_EJJ_69);
        self::assertSame('2026-11-14', self::day($after['date_from']));
        self::assertSame('2026-11-15', self::day($after['date_to']));
    }

    public function testSavingAStandaloneOnlineEventKeepsItsDates(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $before = self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        self::assertNotNull($before['date_from']);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        $this->assertResponseIsSuccessful();
        // When it may stay empty - said right under the date fields
        $this->assertSelectorTextContains('[data-competition-form-target="onlineDatesHelp"]', 'Leave them empty if the event is ongoing');

        $browser->submitForm('Save changes', [
            'competition_form[description]' => 'Still monthly',
        ]);

        $this->assertResponseRedirects();
        $after = self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        self::assertSame('Still monthly', $after['description']);
        self::assertTrue($after['is_online']);
        self::assertNull($after['location']);
        self::assertSame(self::day($before['date_from']), self::day($after['date_from']));
        self::assertSame(self::day($before['date_to']), self::day($after['date_to']));
    }

    public function testAnOnlineEventMayHaveNoDates(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        $browser->submitForm('Save changes', [
            'competition_form[dateFrom]' => '',
            'competition_form[dateTo]' => '',
        ]);

        $this->assertResponseRedirects();
        $after = self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        self::assertNull($after['date_from']);
        self::assertNull($after['date_to']);
    }

    public function testTheUrlFieldShowsTheCurrentSlugBehindTheRealAddress(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_WJPC_2024);
        $this->assertResponseIsSuccessful();
        self::assertSame('wjpc-2024', $crawler->filter('#competition_form_slug')->attr('value'));
        $this->assertSelectorTextSame('[data-slug-prefix]', 'localhost/en/events/');

        $crawler = $browser->request('GET', '/en/edit-event/' . CompetitionSeriesFixture::EDITION_EJJ_69);
        self::assertSame('ejj-69-may-2026', $crawler->filter('#competition_form_slug')->attr('value'));
        $this->assertSelectorTextSame('[data-slug-prefix]', 'localhost/en/series/euro-jigsaw-jam-series/');
    }

    public function testRenamingAnEventKeepsItsUrl(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        $browser->submitForm('Save changes', [
            'competition_form[name]' => 'Euro Jigsaw Jam Reloaded',
        ]);

        $this->assertResponseRedirects();
        $after = self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        self::assertSame('Euro Jigsaw Jam Reloaded', $after['name']);
        self::assertSame('euro-jigsaw-jam', $after['slug']);
    }

    /**
     * A date of a series: back to the page it was opened from, else to the series' dates
     */
    public function testSavingAnEditionGoesBackWhereItWasOpenedElseStaysOnItsForm(): void
    {
        $browser = self::createClient();
        $edition = CompetitionSeriesFixture::EDITION_EJJ_69;
        $form = '/en/edit-event/' . $edition;
        $own = '/en/series/euro-jigsaw-jam-series/ejj-69-may-2026';
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', $form);
        $browser->submitForm('Save changes', ['competition_form[name]' => 'EJJ #69 A']);
        self::assertResponseRedirects($form);

        $browser->request('GET', $form . '?return=' . rawurlencode($own));
        $browser->submitForm('Save changes', ['competition_form[name]' => 'EJJ #69 B']);
        self::assertResponseRedirects($own);

        $browser->request('GET', $form . '?return=' . rawurlencode('//evil.example'));
        $browser->submitForm('Save changes', ['competition_form[name]' => 'EJJ #69 C']);
        self::assertResponseRedirects($form);

        // Its own page is gone with the changed address
        $browser->request('GET', $form . '?return=' . rawurlencode($own));
        $browser->submitForm('Save changes', ['competition_form[slug]' => 'ejj-sixty-nine']);
        self::assertResponseRedirects($form);

        // Somebody who edits only this date may not open the series
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET added_by_player_id = :player WHERE id = :id',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'id' => $edition],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', $form);
        self::assertResponseIsSuccessful();
        $browser->submitForm('Save changes', ['competition_form[name]' => 'EJJ #69 D']);
        self::assertResponseRedirects($form);
    }

    public function testRenamingAnEditionKeepsItsUrl(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/edit-event/' . CompetitionSeriesFixture::EDITION_EJJ_69);
        $browser->submitForm('Save changes', [
            'competition_form[name]' => 'EJJ #69 — June 2026',
        ]);

        $this->assertResponseRedirects();
        self::assertSame('ejj-69-may-2026', self::competitionRow(CompetitionSeriesFixture::EDITION_EJJ_69)['slug']);
    }

    public function testAnEventUrlCanBeChangedOnPurposeAndIsNormalised(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        $browser->submitForm('Save changes', [
            'competition_form[slug]' => '  My New URL ',
        ]);

        $this->assertResponseRedirects();
        self::assertSame('my-new-url', self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE)['slug']);

        $browser->request('GET', '/en/events/my-new-url');
        $this->assertResponseIsSuccessful();
    }

    public function testAnEditionUrlCanBeChangedOnPurpose(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // Used by an edition of another series - an edition's URL is only unique within its own series
        $browser->request('GET', '/en/edit-event/' . CompetitionSeriesFixture::EDITION_EJJ_69);
        $browser->submitForm('Save changes', [
            'competition_form[slug]' => 'puzzle-meetup-1',
        ]);

        $this->assertResponseRedirects();
        self::assertSame('puzzle-meetup-1', self::competitionRow(CompetitionSeriesFixture::EDITION_EJJ_69)['slug']);

        $browser->request('GET', '/en/series/euro-jigsaw-jam-series/puzzle-meetup-1');
        $this->assertResponseIsSuccessful();
    }

    public function testAnEventUrlOfAnotherEventIsAFormError(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        $browser->submitForm('Save changes', [
            'competition_form[name]' => 'Renamed while the URL clashes',
            'competition_form[slug]' => 'WJPC 2024',
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'This address is already taken');
        $after = self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        self::assertSame('euro-jigsaw-jam', $after['slug']);
        self::assertSame('Euro Jigsaw Jam', $after['name']);
    }

    public function testAnEditionUrlOfAnotherEditionOfTheSeriesIsAFormError(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/edit-event/' . CompetitionSeriesFixture::EDITION_EJJ_69);
        $browser->submitForm('Save changes', [
            'competition_form[slug]' => 'ejj-68-february-2026',
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'This address is already taken');
        self::assertSame('ejj-69-may-2026', self::competitionRow(CompetitionSeriesFixture::EDITION_EJJ_69)['slug']);
    }

    public function testAnEditionCannotTakeAStandaloneEventsUrl(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // /en/events/wjpc-2024 must keep reaching the standalone WJPC 2024, not redirect to the edition
        $browser->request('GET', '/en/edit-event/' . CompetitionSeriesFixture::EDITION_EJJ_69);
        $browser->submitForm('Save changes', [
            'competition_form[slug]' => 'wjpc-2024',
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'This address is already taken');
        self::assertSame('ejj-69-may-2026', self::competitionRow(CompetitionSeriesFixture::EDITION_EJJ_69)['slug']);
    }

    public function testAStandaloneEventsUrlReachesItEvenWhenAnEditionSharesTheSlug(): void
    {
        $browser = self::createClient();

        // Possible through older generated edition slugs
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition SET slug = 'wjpc-2024' WHERE id = :id",
            ['id' => CompetitionSeriesFixture::EDITION_EJJ_69],
        );

        $browser->request('GET', '/en/events/wjpc-2024');
        $this->assertResponseIsSuccessful();
    }

    public function testAPastedFullAddressKeepsOnlyItsLastPart(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        $browser->submitForm('Save changes', [
            'competition_form[slug]' => 'https://myspeedpuzzling.com/en/events/Jigsaw-Jäm-2026/?utm_source=x',
        ]);

        $this->assertResponseRedirects();
        self::assertSame('jigsaw-jam-2026', self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE)['slug']);
    }

    public function testAnEmptyOrUnusableUrlIsAFormError(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        $this->assertSelectorExists('#event-address:not([open])');
        $browser->submitForm('Save changes', [
            'competition_form[slug]' => '',
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorExists('#event-address[open]');
        $this->assertSelectorTextContains('body', 'The address cannot be empty');

        $browser->submitForm('Save changes', [
            'competition_form[slug]' => '!!! ???',
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'Use lower-case letters, digits and hyphens');
        self::assertSame('euro-jigsaw-jam', self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE)['slug']);

        // Said in the same round as everything else that is wrong
        $browser->submitForm('Save changes', [
            'competition_form[name]' => '',
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('#event-address[open]', 'Use lower-case letters, digits and hyphens');

        // A refused field is never behind a closed fold, also when the page lands at another one
        $browser->submitForm('Save changes', [
            'competition_form[name]' => '',
            'competition_form[shortcut]' => str_repeat('x', 251),
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorExists('[data-organizer-landing-target-value="event-basics"]');
        $this->assertSelectorExists('#event-address[open]');
    }

    public function testTheCurrentLogoIsShownAndKeptWhenNoNewOneIsUploaded(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::connection($browser)->executeStatement(
            'UPDATE competition SET logo = :logo WHERE id = :id',
            ['logo' => 'competitions/euro-jigsaw-jam.png', 'id' => CompetitionFixture::COMPETITION_RECURRING_ONLINE],
        );

        $crawler = $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('img[alt="Current logo"]'));
        $this->assertSelectorTextContains('body', 'Leave empty to keep the current logo.');

        $browser->submitForm('Save changes');

        $this->assertResponseRedirects();
        self::assertSame('competitions/euro-jigsaw-jam.png', self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE)['logo']);
    }

    /**
     * The logo field says which files work, and a file it cannot use is refused in the same plain words (LogoUpload) -
     * the event, series and organization forms share both.
     */
    public function testTheLogoFieldSaysWhichFilesWorkAndRefusesOthersInPlainWords(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/edit-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE;

        $crawler = $browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        // Read before a file is chosen: inside the drop area, under "Drag and drop"
        self::assertSame('JPG, PNG, GIF or WebP, up to 5 MB.', $crawler->filter('#event-basics .file-drop-area #competition_form_logo_help')->text());
        self::assertSame('image/jpeg,image/png,image/gif,image/webp', $crawler->filter('input[name="competition_form[logo]"]')->attr('accept'));

        $text = sys_get_temp_dir() . '/' . uniqid('logo-', true) . '.png';
        file_put_contents($text, 'Not a picture at all');
        $tooBig = sys_get_temp_dir() . '/' . uniqid('logo-', true) . '.jpg';
        file_put_contents($tooBig, str_repeat('x', 5_100_000));

        foreach ([$text => 'This file is not a picture we can use. Please choose a JPG, PNG, GIF or WebP image.', $tooBig => 'This picture is too big (5.1 MB). Please choose one up to 5 MB.'] as $file => $message) {
            $form = $crawler->selectButton('Save changes')->form();
            $field = $form['competition_form[logo]'];
            self::assertInstanceOf(FileFormField::class, $field);
            $field->upload($file);
            $refused = $browser->submit($form);

            $this->assertResponseStatusCodeSame(422);
            self::assertSame($message, trim($refused->filter('#event-basics .invalid-feedback')->text()));
            self::assertCount(0, $refused->filter('#competition_form_logo_help'), 'the error says it - not twice');
            unlink($file);
        }

        self::assertNull(self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE)['logo']);
    }

    public function testALogoChosenForASaveRefusedForItsUrlIsKeptForTheNextSave(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        // The kept logo lives in the kernel's storage - one kernel for both submits
        $browser->disableReboot();

        $crawler = $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        $form = $crawler->selectButton('Save changes')->form();
        $form['competition_form[slug]'] = 'WJPC 2024';
        self::attachLogo($form);
        $crawler = $browser->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'This address is already taken');
        self::assertLogoKept($crawler);
        $this->assertSelectorTextContains('body', 'Your logo is still here, no need to choose it again.');
        self::assertNull(self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE)['logo']);

        // The next submit has no file - only the kept logo's token
        $form = $crawler->selectButton('Save changes')->form();
        $form['competition_form[slug]'] = 'euro-jigsaw-jam';
        $browser->submit($form);

        $this->assertResponseRedirects();
        $logo = self::competitionRow(CompetitionFixture::COMPETITION_RECURRING_ONLINE)['logo'];
        self::assertIsString($logo);
        self::assertStringStartsWith('competitions/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE . '-', $logo);
    }

    public function testAKeptLogoOfAnEditionTakesThePlaceOfTheCurrentOne(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->disableReboot();
        self::connection($browser)->executeStatement(
            'UPDATE competition SET logo = :logo WHERE id = :id',
            ['logo' => 'competitions/ejj-69.png', 'id' => CompetitionSeriesFixture::EDITION_EJJ_69],
        );

        $crawler = $browser->request('GET', '/en/edit-event/' . CompetitionSeriesFixture::EDITION_EJJ_69);
        $form = $crawler->selectButton('Save changes')->form();
        $form['competition_form[slug]'] = 'ejj-68-february-2026';
        self::attachLogo($form);
        $crawler = $browser->submit($form);

        $this->assertResponseStatusCodeSame(422);
        self::assertLogoKept($crawler);
        self::assertCount(0, $crawler->filter('img[alt="Current logo"]'));
        $this->assertSelectorTextContains('body', 'It replaces the current logo when you save.');

        $form = $crawler->selectButton('Save changes')->form();
        $form['competition_form[slug]'] = 'ejj-69-may-2026';
        $browser->submit($form);

        $this->assertResponseRedirects();
        $logo = self::competitionRow(CompetitionSeriesFixture::EDITION_EJJ_69)['logo'];
        self::assertIsString($logo);
        self::assertStringStartsWith('competitions/' . CompetitionSeriesFixture::EDITION_EJJ_69 . '-', $logo);
    }

    public function testNoLogoNoThumbnail(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_UNAPPROVED);

        self::assertCount(0, $crawler->filter('img[alt="Current logo"]'));
        self::assertStringNotContainsString('Leave empty to keep the current logo.', (string) $browser->getResponse()->getContent());
    }

    /**
     * @return array<string, mixed>
     */
    private static function competitionRow(string $competitionId): array
    {
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT name, slug, description, location, logo, is_online, date_from, date_to FROM competition WHERE id = :id',
            ['id' => $competitionId],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * A draft never submitted says it is a draft and how to publish it - "pending admin approval" only once published
     * (docs/features/organizations/README.md "Drafts")
     */
    public function testANeverSubmittedDraftSaysItIsADraftNotPendingApproval(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        // Not approved, a draft: publishing it sends it to the admins
        $crawler = $browser->request('GET', '/en/edit-event/' . OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-edit-draft-state]', 'This event is a draft: only you and your team can see it.');
        self::assertSelectorTextContains('[data-edit-draft-state]', 'it appears in our lists once an admin approves it');
        self::assertSelectorNotExists('[data-edit-pending-approval]');
        self::assertStringContainsString('/en/publish-event/' . OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT, (string) $crawler->filter('form:has([data-edit-draft-publish])')->attr('action'));

        // Approved already (an approved organization's), a draft: public as soon as it is published
        $browser->request('GET', '/en/edit-event/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT);
        self::assertSelectorTextContains('[data-edit-draft-state]', 'as soon as you publish it');
        self::assertSelectorNotExists('[data-edit-pending-approval]');

        // Published (submitted) and still waiting: now it is pending approval
        $browser->submit($browser->request('GET', '/en/edit-event/' . OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT)->filter('[data-edit-draft-publish]')->form());
        self::assertResponseRedirects('/en/edit-event/' . OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT);
        $browser->followRedirect();
        self::assertSelectorNotExists('[data-edit-draft-state]');
        self::assertSelectorTextContains('[data-edit-pending-approval]', "Waiting for an admin's approval");
    }

    /**
     * An event without its own logo shows its organization's (EventLogo); with one, "Use the logo of … instead" removes
     * its own - the column only, an upload in the same save would win
     */
    public function testAnOwnLogoGivesWayToTheOrganizations(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::connection($browser)->executeStatement("UPDATE organization SET logo = 'organizations/riverbend-logo.png' WHERE id = :id", ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        self::connection($browser)->executeStatement("UPDATE competition SET logo = 'competitions/open-logo.png' WHERE id = :id", ['id' => OrganizationFixture::COMPETITION_RIVERBEND_OPEN]);

        $browser->request('GET', '/en/edit-event/' . OrganizationFixture::COMPETITION_RIVERBEND_OPEN);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-logo-use-inherited]', 'Use the logo of ' . OrganizationFixture::ORGANIZATION_RIVERBEND_NAME . ' instead');
        self::assertSelectorTextContains('[data-logo-remove-help]', "Saving removes this event's own logo. A new file you choose wins.");
        self::assertSelectorNotExists('[data-logo-inherited]');

        $browser->submitForm('Save changes', ['competition_form[removeLogo]' => true]);
        $this->assertResponseRedirects();
        self::assertNull(self::competitionRow(OrganizationFixture::COMPETITION_RIVERBEND_OPEN)['logo']);

        $browser->request('GET', '/en/edit-event/' . OrganizationFixture::COMPETITION_RIVERBEND_OPEN);
        self::assertSelectorTextContains('[data-logo-inherited]', 'Uses the logo of ' . OrganizationFixture::ORGANIZATION_RIVERBEND_NAME . '.');
        self::assertSelectorNotExists('[data-logo-use-inherited]');
    }

    /**
     * The day of a stored date - the form works with days, so a time of day in a fixture row does not survive a save
     */
    private static function day(mixed $value): string
    {
        self::assertIsString($value);

        return substr($value, 0, 10);
    }

    private static function connection(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
