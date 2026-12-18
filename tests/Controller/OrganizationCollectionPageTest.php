<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The page where a collection is attached to an organization, handed over and taken out again
 * (docs/features/collections/organization-collections.md, decision 6) - its forms, end to end, on one kept kernel:
 * the holder attaches, a team member hands it over and takes it out, somebody else gets no page.
 */
final class OrganizationCollectionPageTest extends WebTestCase
{
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string URL = '/en/collection/' . self::COLLECTION . '/organization';

    public function testTheHolderAttachesATeamMemberHandsItOverAndTakesItOut(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        // Somebody outside the team: no page
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(404);

        // The holder attaches it
        TestingLogin::asPlayer($browser, self::HOLDER);
        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('[data-testid="organization-collection-attach"]')->form();
        $form['organizationId']->setValue(OrganizationFixture::ORGANIZATION_RIVERBEND);
        $browser->submit($form);
        self::assertResponseRedirects('/en/collection/' . self::COLLECTION);
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND, $database->fetchOne('SELECT organization_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));

        // A team member hands it over to themselves
        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('[data-testid="organization-collection-hand-over"]')->form();
        $form['newHolderId']->setValue(self::TEAM);
        $browser->submit($form);
        self::assertResponseRedirects('/en/collection/' . self::COLLECTION);
        self::assertSame(self::TEAM, $database->fetchOne('SELECT player_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));

        // The former holder, still on the team, takes it out: it is the new holder's own, and the page they act from
        // is the organization's - the collection is not theirs to see any more
        TestingLogin::asPlayer($browser, self::HOLDER);
        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $browser->submit($crawler->filter('[data-testid="organization-collection-detach"]')->form());
        self::assertResponseRedirects('/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG);
        self::assertNull($database->fetchOne('SELECT organization_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
        self::assertSame(self::TEAM, $database->fetchOne('SELECT player_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
    }
}
