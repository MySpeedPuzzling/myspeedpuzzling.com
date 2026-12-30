<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\SeriesEditionScenario;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UploadsCompetitionLogos;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EditCompetitionSeriesControllerTest extends WebTestCase
{
    use UploadsCompetitionLogos;

    public function testTheUrlFieldShowsTheCurrentSlugBehindTheRealAddress(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/edit-series/' . CompetitionSeriesFixture::SERIES_EJJ);

        $this->assertResponseIsSuccessful();
        self::assertSame('euro-jigsaw-jam-series', $crawler->filter('#competition_form_slug')->attr('value'));
        $this->assertSelectorTextSame('[data-slug-prefix]', 'localhost/en/series/');
        $this->assertSelectorTextSame('#competition_form_logo_help', 'JPG, PNG, GIF or WebP, up to 5 MB.');
        $this->assertSelectorTextContains('#competition_form_name_help', 'in front of the name of every date');
    }

    /**
     * Deleting a series drops the link of every time linked to it (FK SET NULL for series picks, its editions' times as
     * today) - the confirmation says so in one static sentence (docs/features/events-page/high-frequency-series.md P21)
     */
    public function testTheDeleteConfirmationSaysResultsStayWithoutTheEvent(): void
    {
        $browser = self::createClient();
        $seriesId = new SeriesEditionScenario(self::getContainer())->series();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/edit-series/' . $seriesId);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains(
            '[data-series-delete-note]',
            'Times players saved themselves stay in their profiles.',
        );
    }

    public function testRenamingASeriesKeepsItsUrl(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/edit-series/' . CompetitionSeriesFixture::SERIES_EJJ);
        $browser->submitForm('Save changes', [
            'competition_form[name]' => 'Euro Jigsaw Jam Monthly',
        ]);

        $this->assertResponseRedirects();
        $after = self::seriesRow(CompetitionSeriesFixture::SERIES_EJJ);
        self::assertSame('Euro Jigsaw Jam Monthly', $after['name']);
        self::assertSame('euro-jigsaw-jam-series', $after['slug']);
    }

    public function testRenamingAnInPersonSeriesKeepsItsUrl(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/edit-series/' . CompetitionSeriesFixture::SERIES_OFFLINE);
        $browser->submitForm('Save changes', [
            'competition_form[name]' => 'Puzzle Meetup Prague & Brno',
        ]);

        $this->assertResponseRedirects();
        $after = self::seriesRow(CompetitionSeriesFixture::SERIES_OFFLINE);
        self::assertSame('Puzzle Meetup Prague & Brno', $after['name']);
        self::assertSame('puzzle-meetup-prague', $after['slug']);
    }

    public function testTheLocationOfAnInPersonSeriesCanBeLeftEmpty(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/edit-series/' . CompetitionSeriesFixture::SERIES_OFFLINE);
        $this->assertSelectorTextContains('[data-competition-form-target="seriesLocationHelp"]', 'Each date has its own location');

        $browser->submitForm('Save changes', [
            'competition_form[location]' => '',
        ]);

        $this->assertResponseRedirects();
        self::assertNull(self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT location FROM competition_series WHERE id = :id',
            ['id' => CompetitionSeriesFixture::SERIES_OFFLINE],
        ));
    }

    public function testASeriesUrlCanBeChangedOnPurposeAndIsNormalised(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/edit-series/' . CompetitionSeriesFixture::SERIES_EJJ);
        $browser->submitForm('Save changes', [
            'competition_form[slug]' => 'Euro Jigsaw Jam',
        ]);

        $this->assertResponseRedirects();
        self::assertSame('euro-jigsaw-jam', self::seriesRow(CompetitionSeriesFixture::SERIES_EJJ)['slug']);

        $browser->request('GET', '/en/series/euro-jigsaw-jam');
        $this->assertResponseIsSuccessful();
        $browser->request('GET', '/en/series/euro-jigsaw-jam/ejj-69-may-2026');
        $this->assertResponseIsSuccessful();
    }

    public function testAUrlOfAnotherSeriesIsAFormError(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/edit-series/' . CompetitionSeriesFixture::SERIES_EJJ);
        $browser->submitForm('Save changes', [
            'competition_form[slug]' => 'puzzle-meetup-prague',
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'This address is already taken');
        self::assertSame('euro-jigsaw-jam-series', self::seriesRow(CompetitionSeriesFixture::SERIES_EJJ)['slug']);

        // Said in the same round as everything else that is wrong
        $browser->submitForm('Save changes', ['competition_form[name]' => '']);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('#series-address[open]', 'This address is already taken');
    }

    public function testTheCurrentLogoIsShownAndKept(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_series SET logo = :logo WHERE id = :id',
            ['logo' => 'competitions/ejj.png', 'id' => CompetitionSeriesFixture::SERIES_EJJ],
        );

        $crawler = $browser->request('GET', '/en/edit-series/' . CompetitionSeriesFixture::SERIES_EJJ);
        self::assertCount(1, $crawler->filter('img[alt="Current logo"]'));
        $this->assertSelectorTextContains('body', 'Leave empty to keep the current logo.');

        $browser->submitForm('Save changes');

        $this->assertResponseRedirects();
        self::assertSame('competitions/ejj.png', self::seriesRow(CompetitionSeriesFixture::SERIES_EJJ)['logo']);
    }

    public function testALogoChosenForASaveRefusedForItsUrlIsKeptForTheNextSave(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        // The kept logo lives in the kernel's storage - one kernel for both submits
        $browser->disableReboot();
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_series SET logo = :logo WHERE id = :id',
            ['logo' => 'competitions/ejj.png', 'id' => CompetitionSeriesFixture::SERIES_EJJ],
        );

        $crawler = $browser->request('GET', '/en/edit-series/' . CompetitionSeriesFixture::SERIES_EJJ);
        $form = $crawler->selectButton('Save changes')->form();
        $form['competition_form[slug]'] = 'puzzle-meetup-prague';
        self::attachLogo($form);
        $crawler = $browser->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'This address is already taken');
        self::assertLogoKept($crawler);
        // The new logo is previewed instead of the stored one
        self::assertCount(0, $crawler->filter('img[alt="Current logo"]'));
        self::assertSame('competitions/ejj.png', self::seriesRow(CompetitionSeriesFixture::SERIES_EJJ)['logo']);

        // The next submit has no file - only the kept logo's token
        $form = $crawler->selectButton('Save changes')->form();
        $form['competition_form[slug]'] = 'euro-jigsaw-jam-series';
        $browser->submit($form);

        $this->assertResponseRedirects();
        $logo = self::seriesRow(CompetitionSeriesFixture::SERIES_EJJ)['logo'];
        self::assertIsString($logo);
        self::assertStringStartsWith('competitions/' . CompetitionSeriesFixture::SERIES_EJJ . '-', $logo);
    }

    /**
     * @return array<string, mixed>
     */
    private static function seriesRow(string $seriesId): array
    {
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT name, slug, logo FROM competition_series WHERE id = :id',
            ['id' => $seriesId],
        );
        self::assertIsArray($row);

        return $row;
    }
}
