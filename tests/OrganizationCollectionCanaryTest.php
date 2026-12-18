<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An organization's collection (docs/features/collections/organization-collections.md) must never tell who is on the
 * team (O13): no page outside the team names the holder or who added a puzzle, the holder's library and API v1 do not
 * list it to others, and a draft organization or a collection only for the team stays with the team (O12). **Add every
 * new surface that shows an organization's collection.**
 *
 * Cast: HOLDER = PLAYER_WITH_STRIPE (Sarah Williams, the organization's creator) holds COLLECTION_STRIPE_TREFL - the
 * only collection holding PUZZLE_1000_04 -, attached to ORGANIZATION_RIVERBEND; TEAM = PLAYER_WITH_FAVORITES (Michael
 * Johnson, maintainer) added PUZZLE_1000_04; STRANGER = PLAYER_ADMIN (signed in, not on the team - admins are not).
 * Every "not shown" has its positive control: the team sees the same sentinel.
 */
final class OrganizationCollectionCanaryTest extends WebTestCase
{
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string HOLDER_NAME = 'Sarah Williams';
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string TEAM_NAME = 'Michael Johnson';
    private const string STRANGER = PlayerFixture::PLAYER_ADMIN;

    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string COLLECTION_NAME = 'My Trefl Collection';
    private const string SENTINEL = PuzzleFixture::PUZZLE_1000_04;

    private const string COLLECTION_URL = '/en/collection/' . self::COLLECTION;
    private const string ORGANIZATION_URL = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG;
    private const string LIBRARY_URL = '/en/puzzle-library/' . self::HOLDER;

    public function testNobodyOutsideTheTeamLearnsWhoHoldsItOrWhoAdded(): void
    {
        $browser = self::createClient();
        $this->attach(OrganizationFixture::ORGANIZATION_RIVERBEND);

        foreach ([null, self::STRANGER] as $viewer) {
            $this->signIn($browser, $viewer);
            $who = $viewer ?? 'a guest';

            $organization = $this->page($browser, self::ORGANIZATION_URL);
            self::assertStringContainsString('data-org-collection="' . self::COLLECTION . '"', $organization, "No canary: {$who} does not see the organization's collection.");
            $this->assertNoTeam($organization, "organization page for {$who}");

            $collection = $this->page($browser, self::COLLECTION_URL);
            self::assertStringContainsString(self::SENTINEL, $collection, "No canary: {$who} does not see the collection's puzzles.");
            self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $collection);
            $this->assertNoTeam($collection, "collection page for {$who}");
            self::assertStringNotContainsString('collection-added-by', $collection);

            $library = $this->page($browser, self::LIBRARY_URL);
            self::assertStringNotContainsString(self::COLLECTION_NAME, $library, "The holder's library lists the organization's collection to {$who}.");
        }

        // A signed-in player outside the team may ask the organization
        self::assertStringContainsString('organization-collection-ask', $this->page($browser, self::COLLECTION_URL));

        // API v1: never in the holder's lists for anybody else
        $this->authenticate($browser, self::STRANGER);
        foreach (['/collections', '/library'] as $list) {
            $browser->request('GET', '/api/v1/players/' . self::HOLDER . $list);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString(self::COLLECTION, (string) $browser->getResponse()->getContent(), "API v1 {$list} lists the organization's collection to a stranger.");
        }
    }

    public function testTheTeamSeesWhoAddedAndCanManage(): void
    {
        $browser = self::createClient();
        $this->attach(OrganizationFixture::ORGANIZATION_RIVERBEND);

        $this->signIn($browser, self::HOLDER);
        $collection = $this->page($browser, self::COLLECTION_URL);
        self::assertStringContainsString('collection-added-by', $collection);
        self::assertStringContainsString(self::TEAM_NAME, $collection);
        self::assertStringContainsString('/en/collection/' . self::COLLECTION . '/organization', $collection);

        // The holder's own library still has it, naming the organization
        self::assertStringContainsString(self::COLLECTION_NAME, $this->page($browser, self::LIBRARY_URL));
    }

    public function testADraftOrganizationAndATeamOnlyCollectionStayWithTheTeam(): void
    {
        $browser = self::createClient();
        // The draft organization is PLAYER_WITH_STRIPE's too
        $this->attach(OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT);

        foreach ([null, self::STRANGER] as $viewer) {
            $this->signIn($browser, $viewer);
            $browser->request('GET', self::COLLECTION_URL);
            self::assertStringNotContainsString(self::SENTINEL, (string) $browser->getResponse()->getContent(), 'A draft organization\'s collection was shown outside its team.');
        }

        $this->signIn($browser, self::HOLDER);
        self::assertStringContainsString(self::SENTINEL, $this->page($browser, self::COLLECTION_URL));

        // A private collection of a public organization: only its team, on the organization page too
        $this->attach(OrganizationFixture::ORGANIZATION_RIVERBEND);
        $this->database()->executeStatement("UPDATE collection SET visibility = 'private' WHERE id = :id", ['id' => self::COLLECTION]);

        foreach ([null, self::STRANGER] as $viewer) {
            $this->signIn($browser, $viewer);
            self::assertStringNotContainsString(self::COLLECTION, $this->page($browser, self::ORGANIZATION_URL));
            $browser->request('GET', self::COLLECTION_URL);
            self::assertStringNotContainsString(self::SENTINEL, (string) $browser->getResponse()->getContent());
        }

        $this->signIn($browser, self::TEAM);
        self::assertStringContainsString('data-org-collection="' . self::COLLECTION . '"', $this->page($browser, self::ORGANIZATION_URL));
        self::assertStringContainsString(self::SENTINEL, $this->page($browser, self::COLLECTION_URL));
    }

    private function attach(string $organizationId): void
    {
        $database = $this->database();
        $database->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => $organizationId, 'id' => self::COLLECTION]);
        $database->executeStatement(
            'UPDATE collection_item SET added_by_id = :team, added_by_someone_else = true WHERE collection_id = :id AND puzzle_id = :puzzle',
            ['team' => self::TEAM, 'id' => self::COLLECTION, 'puzzle' => self::SENTINEL],
        );
    }

    private function assertNoTeam(string $content, string $where): void
    {
        foreach ([self::HOLDER, self::HOLDER_NAME, self::TEAM, self::TEAM_NAME] as $trace) {
            self::assertStringNotContainsString($trace, $content, "The {$where} names somebody on the team ({$trace}).");
        }
    }

    private function signIn(KernelBrowser $browser, null|string $playerId): void
    {
        $browser->setServerParameters([]);
        $browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }
    }

    private function page(KernelBrowser $browser, string $url): string
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $browser->getResponse()->getContent();
    }

    private function authenticate(KernelBrowser $browser, string $playerId): void
    {
        $browser->setServerParameters([]);
        $browser->restart();
        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken(
            $browser,
            OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
            $playerId,
            ['collections:read'],
        ));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
