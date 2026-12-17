<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture as F;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Names in public results" (docs/features/competitions-management/participant-names-privacy.md): the organiser's page.
 */
final class ParticipantNamesSettingsControllerTest extends WebTestCase
{
    private const string URL = '/en/names-in-results/' . F::COMPETITION_RESULTS_CUP;

    public function testOnlyTheEventsOrganisersOpenIt(): void
    {
        $browser = self::createClient();

        $browser->request('GET', self::URL);
        self::assertResponseRedirects();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(403);
    }

    public function testThePreviewShowsTheEventsOwnNamesInBothOrders(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $preview = $crawler->filter('[data-participant-names-preview]')->text();
        self::assertStringContainsString('Anna Fast', $preview);
        self::assertStringContainsString('Anna F.', $preview);
        self::assertStringContainsString('Fast A.', $preview);
        // Full names is the default
        self::assertSame('full', $crawler->filter('input[name="participant_names_form[shown]"]:checked')->attr('value'));
    }

    public function testSavingStoresTheChoice(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::URL);
        $browser->submit($crawler->filter('form[data-participant-names-form]')->form([
            'participant_names_form[shown]' => 'after_event',
            'participant_names_form[order]' => 'last_first',
        ]));
        self::assertResponseRedirects(self::URL);

        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT participant_names, participant_name_order FROM competition WHERE id = :id',
            ['id' => F::COMPETITION_RESULTS_CUP],
        );
        self::assertSame(['participant_names' => 'after_event', 'participant_name_order' => 'last_first'], $row);

        // Back to full names, first name first: both stored as null
        $crawler = $browser->request('GET', self::URL);
        $browser->submit($crawler->filter('form[data-participant-names-form]')->form([
            'participant_names_form[shown]' => 'full',
            'participant_names_form[order]' => 'first_last',
        ]));
        self::assertResponseRedirects(self::URL);
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT participant_names, participant_name_order FROM competition WHERE id = :id',
            ['id' => F::COMPETITION_RESULTS_CUP],
        );
        self::assertSame(['participant_names' => null, 'participant_name_order' => null], $row);
    }

    public function testAfterTheEventNeedsADate(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = :id',
            ['id' => F::COMPETITION_RESULTS_CUP],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::URL);
        self::assertCount(1, $crawler->filter('[data-participant-names-undated]'));
        $browser->submit($crawler->filter('form[data-participant-names-form]')->form([
            'participant_names_form[shown]' => 'after_event',
            'participant_names_form[order]' => 'first_last',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertNull(self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT participant_names FROM competition WHERE id = :id',
            ['id' => F::COMPETITION_RESULTS_CUP],
        ));

        // "Always" needs no date
        $crawler = $browser->request('GET', self::URL);
        $browser->submit($crawler->filter('form[data-participant-names-form]')->form([
            'participant_names_form[shown]' => 'always',
            'participant_names_form[order]' => 'first_last',
        ]));
        self::assertResponseRedirects(self::URL);
    }

    public function testTheMoreTabAndTheToolkitLinkIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (['/en/manage-event/' . F::COMPETITION_RESULTS_CUP . '/more', '/en/manage-event-toolkit/' . F::COMPETITION_RESULTS_CUP] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertGreaterThan(0, $crawler->filter('[data-participant-names-link]')->count(), $url);
        }
    }
}
