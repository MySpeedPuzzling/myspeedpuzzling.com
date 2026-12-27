<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Who can see <collection>" end to end (docs/features/collections/home-collection/sharing.md).
 * PLAYER_WITH_STRIPE (member) owns COLLECTION_STRIPE_TREFL; PLAYER_REGULAR (no membership) owns COLLECTION_PRIVATE.
 */
final class CollectionSharingControllerTest extends WebTestCase
{
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string COLLECTION_URL = '/en/who-can-see-collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string MAIN_URL = '/en/who-can-see-collection/main';

    public function testGuestIsSentToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::COLLECTION_URL);

        self::assertResponseRedirects();
    }

    public function testTheOwnerAddsSomebodyThroughThePickerAndRemovesThemAgain(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);

        $crawler = $browser->request('GET', self::COLLECTION_URL);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="collection-sharing-empty"]');

        $form = $crawler->selectButton('Add')->form();
        $form['share_collection_form[players]'] = PlayerFixture::PLAYER_ADMIN;
        $browser->submit($form);
        self::assertResponseRedirects(self::COLLECTION_URL);

        $crawler = $browser->request('GET', self::COLLECTION_URL);
        self::assertSelectorExists('[data-testid="collection-sharing-list"]');
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->viewers($browser, CollectionFixture::COLLECTION_STRIPE_TREFL));

        $browser->submit($crawler->filter('form[action$="/' . PlayerFixture::PLAYER_ADMIN . '/remove"]')->form());
        self::assertResponseRedirects(self::COLLECTION_URL);
        self::assertSame([], $this->viewers($browser, CollectionFixture::COLLECTION_STRIPE_TREFL));
    }

    public function testAFavouriteIsOneTapAway(): void
    {
        $browser = self::createClient();
        // PLAYER_WITH_FAVORITES follows PLAYER_REGULAR and PLAYER_ADMIN
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', self::MAIN_URL);
        self::assertResponseIsSuccessful();

        $chip = $crawler->filter('form[action$="/' . PlayerFixture::PLAYER_ADMIN . '/add"]');
        self::assertCount(1, $chip);
        $browser->submit($chip->form());
        self::assertResponseRedirects(self::MAIN_URL);

        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->viewers($browser, null, PlayerFixture::PLAYER_WITH_FAVORITES));

        // Already chosen = no longer suggested
        $crawler = $browser->request('GET', self::MAIN_URL);
        self::assertCount(0, $crawler->filter('form[action$="/' . PlayerFixture::PLAYER_ADMIN . '/add"]'));
        self::assertCount(1, $crawler->filter('form[action$="/' . PlayerFixture::PLAYER_ADMIN . '/remove"]'));
    }

    public function testSubmittingNobodyIsAnswered422NotA200TurboWouldDrop(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);

        $crawler = $browser->request('GET', self::COLLECTION_URL);
        $browser->submit($crawler->selectButton('Add')->form());

        self::assertResponseStatusCodeSame(422);
    }

    public function testPostsWithoutACsrfTokenAreRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (gen_uuid_v7(), :owner, NULL, :viewer, " . TestClock::SQL_NOW . ")",
            ['owner' => self::MEMBER, 'viewer' => PlayerFixture::PLAYER_ADMIN],
        );

        $browser->request('POST', self::COLLECTION_URL . '/' . PlayerFixture::PLAYER_REGULAR . '/add');
        self::assertResponseStatusCodeSame(403);

        $browser->request('POST', self::MAIN_URL . '/' . PlayerFixture::PLAYER_ADMIN . '/remove');
        self::assertResponseStatusCodeSame(403);

        self::assertSame([], $this->viewers($browser, CollectionFixture::COLLECTION_STRIPE_TREFL));
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->viewers($browser, null));
    }

    public function testCustomCollectionsNeedAMembershipToAddButTheMainCollectionIsEverybodys(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/who-can-see-collection/' . CollectionFixture::COLLECTION_PRIVATE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->selectButton('Add'));
        self::assertSelectorExists('[data-bs-target="#membersExclusiveModal"]');

        // A hand-made POST does not get past the gate either
        $browser->request('POST', '/en/who-can-see-collection/' . CollectionFixture::COLLECTION_PRIVATE, [
            'share_collection_form' => ['players' => PlayerFixture::PLAYER_ADMIN],
        ]);
        self::assertResponseRedirects('/en/who-can-see-collection/' . CollectionFixture::COLLECTION_PRIVATE);
        self::assertSame([], $this->viewers($browser, CollectionFixture::COLLECTION_PRIVATE, PlayerFixture::PLAYER_REGULAR));

        // The main collection: the picker is there
        $crawler = $browser->request('GET', self::MAIN_URL);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->selectButton('Add'));
    }

    public function testSomebodyElsesCollectionIsNotFound(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);

        $browser->request('GET', '/en/who-can-see-collection/' . CollectionFixture::COLLECTION_PRIVATE);
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/en/who-can-see-collection/not-a-uuid');
        self::assertResponseStatusCodeSame(404);
    }

    public function testThePageSaysWhereTheCollectionStandsAndWarnsAPrivateProfile(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);

        $browser->request('GET', self::COLLECTION_URL);
        self::assertSelectorExists('.status-line[data-testid="collection-sharing-status"] a');
        self::assertSelectorNotExists('[data-testid="collection-sharing-private-profile"]');

        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::MEMBER]);
        $database->executeStatement(
            "INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (gen_uuid_v7(), :owner, :collection, :viewer, " . TestClock::SQL_NOW . ")",
            ['owner' => self::MEMBER, 'collection' => CollectionFixture::COLLECTION_STRIPE_TREFL, 'viewer' => PlayerFixture::PLAYER_ADMIN],
        );

        // One notice: "Confirm your e-mail" waits while the people chosen cannot open the collection
        $crawler = $browser->request('GET', self::COLLECTION_URL);
        self::assertSelectorNotExists('[data-testid="collection-sharing-status"] a');
        self::assertSame(['collection-sharing-private-profile'], $crawler->filter('.notice')->extract(['data-testid']));
        self::assertSelectorExists('[data-testid="collection-sharing-not-on-profile-list"]');
    }

    /**
     * Chosen by her code, private to the owner: the row says "Hidden Puzzler" and leads nowhere
     */
    public function testAHiddenPlayersRowLeadsNowhere(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);

        foreach ([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            $browser->getContainer()->get(Connection::class)->executeStatement(
                "INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (gen_uuid_v7(), :owner, :collection, :viewer, " . TestClock::SQL_NOW . ")",
                ['owner' => self::MEMBER, 'collection' => CollectionFixture::COLLECTION_STRIPE_TREFL, 'viewer' => $viewer],
            );
        }

        $crawler = $browser->request('GET', self::COLLECTION_URL);
        $row = $crawler->filter('[data-testid="collection-sharing-list"] > li')->reduce(
            static fn (Crawler $row): bool => $row->filter('[data-testid="collection-sharing-masked"]')->count() === 1,
        );
        self::assertCount(1, $row);
        self::assertSelectorTextContains('[data-testid="collection-sharing-masked"]', 'Hidden Puzzler');
        self::assertCount(0, $row->filter('a'));
        self::assertCount(0, $row->filter('[data-player-card]'));
        // Her id stands only in the owner's own forms
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, (string) preg_replace('~<form\b.*?</form>~s', '', $row->html()));
        self::assertCount(1, $row->filter('form[action$="/' . PlayerFixture::PLAYER_PRIVATE . '/remove"]'));

        // Everybody else's row is a link to the profile
        self::assertCount(1, $crawler->filter('[data-testid="collection-sharing-list"] a.player-line[href*="' . PlayerFixture::PLAYER_ADMIN . '"]'));
    }

    /**
     * A member picks the people right in the collection form (types-and-look.md, 1b part B) - no detour to this page; the
     * main collection's form still leads here while nobody is chosen
     */
    public function testSavingOnlyPeopleIChooseNeedsNoDetourAnyMore(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);

        $crawler = $browser->request('GET', '/en/edit-collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="collection_form"]')->form();
        $form['collection_form[visibility]'] = 'shared';
        $browser->submit($form);
        self::assertResponseRedirects('/en/puzzle-library/' . self::MEMBER);

        $crawler = $browser->request('GET', '/en/edit-puzzle-collection/' . self::MEMBER);
        $form = $crawler->filter('form[name="edit_system_collection_form"]')->form();
        $form['edit_system_collection_form[visibility]'] = 'shared';
        $browser->submit($form);
        self::assertResponseRedirects(self::MAIN_URL);
    }

    public function testTheCollectionPageCarriesTheSharedWithPillForTheOwner(): void
    {
        $browser = self::createClient();
        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        $database->executeStatement(
            "INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (gen_uuid_v7(), :owner, :collection, :viewer, " . TestClock::SQL_NOW . ")",
            ['owner' => self::MEMBER, 'collection' => CollectionFixture::COLLECTION_STRIPE_TREFL, 'viewer' => PlayerFixture::PLAYER_ADMIN],
        );

        TestingLogin::asPlayer($browser, self::MEMBER);
        $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL);
        self::assertSelectorTextContains('[data-testid="collection-shared-with-pill"]', 'Shared with 1');

        $browser->request('GET', '/en/puzzle-library/' . self::MEMBER);
        self::assertSelectorTextContains('[data-testid="library-shared-with"]', 'Shared with 1');
    }

    /**
     * @return list<string>
     */
    private function viewers(KernelBrowser $browser, null|string $collectionId, string $ownerId = self::MEMBER): array
    {
        $database = $browser->getContainer()->get(Connection::class);

        /** @var list<string> $ids */
        $ids = $collectionId === null
            ? $database->executeQuery('SELECT viewer_id FROM collection_viewer WHERE owner_id = :owner AND collection_id IS NULL', ['owner' => $ownerId])->fetchFirstColumn()
            : $database->executeQuery('SELECT viewer_id FROM collection_viewer WHERE owner_id = :owner AND collection_id = :collection', ['owner' => $ownerId, 'collection' => $collectionId])->fetchFirstColumn();

        return $ids;
    }
}
