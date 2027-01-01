<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ShareCollectionWith;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The collection form of step 1b (docs/features/collections/types-and-look.md): type, icon, colour and "Only people I
 * choose" with the people in the same submit; the look on the pages; the quiet "Counts as your puzzles" line.
 */
final class CollectionTypeFormTest extends WebTestCase
{
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const array FRAME = ['HTTP_TURBO_FRAME' => 'modal-frame'];

    public function testCreateWithATypeALookAndPeopleInOneSubmit(): void
    {
        $browser = $this->member();

        $crawler = $browser->request('GET', '/en/create-collection', server: self::FRAME);
        self::assertResponseIsSuccessful();
        // The modal: an explicit action, the seven types, "Only me" checked
        $form = $crawler->filter('form[name="collection_form"]');
        self::assertStringEndsWith('/en/create-collection', (string) $form->attr('action'));
        self::assertCount(0, $crawler->filter('[data-controller~="leave-question"]'), 'A new one asks nothing on the way out');
        self::assertSame(['owned', 'wishlist', 'ordered', 'to_do', 'practice', 'sold', 'list'], $crawler->filter('input[name="collection_form[type]"]')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        self::assertSame('private', $crawler->filter('input[name="collection_form[visibility]"]:checked')->attr('value'));
        self::assertCount(24, $crawler->filter('input[name="collection_form[icon]"]'));
        self::assertCount(10, $crawler->filter('input[name="collection_form[color]"]'));
        // The player search waits in a template until "Only people I choose" is picked
        self::assertCount(1, $crawler->filter('template[data-collection-form-target="peopleTemplate"]'));

        // What the browser sends once the template is drawn
        /** @var array{collection_form: array<string, mixed>} $values */
        $values = $form->form()->getPhpValues();
        $values['collection_form'] = [
            'name' => 'Coming by post',
            'type' => 'ordered',
            'icon' => 'gift',
            'color' => 'teal',
            'visibility' => 'shared',
            'players' => PlayerFixture::PLAYER_ADMIN . ',' . PlayerFixture::PLAYER_REGULAR,
        ] + $values['collection_form'];
        $browser->request('POST', '/en/create-collection', $values, server: self::FRAME);
        // No detour to the sharing page
        self::assertResponseRedirects('/en/puzzle-library/' . self::MEMBER);

        $row = $this->database()->fetchAssociative("SELECT id, type, icon, color, visibility FROM collection WHERE player_id = :player AND name = 'Coming by post'", ['player' => self::MEMBER]);
        self::assertIsArray($row);
        // Teal is what Ordered brings: stored as nothing, it follows the type
        self::assertSame(['ordered', 'gift', null, 'shared'], [$row['type'], $row['icon'], $row['color'], $row['visibility']]);
        self::assertIsString($row['id']);
        self::assertEqualsCanonicalizing([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR], $this->viewers($row['id']));
    }

    public function testEditShowsThePeopleAndSavesWhatChanged(): void
    {
        $browser = $this->member();
        $this->share(CollectionFixture::COLLECTION_STRIPE_TREFL, PlayerFixture::PLAYER_ADMIN);
        $this->database()->update('collection', ['visibility' => 'shared'], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);

        $crawler = $browser->request('GET', '/en/edit-collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL, server: self::FRAME);
        self::assertResponseIsSuccessful();
        $asks = '[data-controller~="leave-question"] form[name="collection_form"]';
        self::assertCount(1, $crawler->filter($asks), 'A change not saved: closing the window asks');
        self::assertCount(1, $browser->request('GET', '/en/edit-collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL)->filter($asks), '…and so does the page');
        // Shared already: the field is right there, with the person chosen
        $field = $crawler->filter('input[name="collection_form[players]"]');
        self::assertCount(1, $field);
        self::assertCount(0, $crawler->filter('template[data-collection-form-target="peopleTemplate"]'));
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $field->attr('value'));

        $form = $crawler->filter('form[name="collection_form"]')->form();
        $browser->submit($form, ['collection_form[players]' => PlayerFixture::PLAYER_REGULAR, 'collection_form[type]' => 'practice']);
        self::assertResponseRedirects();
        self::assertSame([PlayerFixture::PLAYER_REGULAR], $this->viewers(CollectionFixture::COLLECTION_STRIPE_TREFL));
        self::assertSame('practice', $this->database()->fetchOne('SELECT type FROM collection WHERE id = :id', ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]));
    }

    public function testWithoutThePeopleFieldThePeopleStay(): void
    {
        $browser = $this->member();
        $this->share(CollectionFixture::COLLECTION_STRIPE_TREFL, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/edit-collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL);
        $token = $crawler->filter('input[name="collection_form[_token]"]')->attr('value');

        // A form whose people field never got drawn (no JavaScript, an old cached modal): nobody is taken off
        $browser->request('POST', '/en/edit-collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL, ['collection_form' => [
            'name' => 'Trefl shelf',
            'type' => 'owned',
            'visibility' => 'shared',
            '_token' => $token,
        ]]);
        self::assertResponseRedirects();
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->viewers(CollectionFixture::COLLECTION_STRIPE_TREFL));
    }

    public function testAWishlistIsCreatedAndAnUnknownTypeIsAFormError(): void
    {
        $browser = $this->member();

        foreach (['sometimes' => 422, 'wishlist' => 302] as $type => $status) {
            $form = $browser->request('GET', '/en/create-collection')->filter('form[name="collection_form"]')->form();
            /** @var array{collection_form: array<string, mixed>} $values */
            $values = $form->getPhpValues();
            $values['collection_form']['name'] = 'Wishes';
            $values['collection_form']['type'] = $type;
            unset($values['collection_form']['players']);

            $browser->request('POST', '/en/create-collection', $values);
            self::assertResponseStatusCodeSame($status, $type);
        }

        self::assertSame(['wishlist'], $this->database()->fetchFirstColumn("SELECT type FROM collection WHERE name = 'Wishes'"));
    }

    public function testWithoutAMembershipTheTypeAndLookStayAsTheyAre(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->database()->update('collection', ['type' => 'to_do', 'icon' => 'moon'], ['id' => CollectionFixture::COLLECTION_PRIVATE]);

        $crawler = $browser->request('GET', '/en/edit-collection/' . CollectionFixture::COLLECTION_PRIVATE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name="collection_form[type]"]'));
        self::assertCount(0, $crawler->filter('input[name="collection_form[players]"]'));

        $form = $crawler->filter('form[name="collection_form"]')->form();
        /** @var array{collection_form: array<string, mixed>} $values */
        $values = $form->getPhpValues();
        $values['collection_form']['type'] = 'owned';
        $values['collection_form']['icon'] = 'star';
        $browser->request('POST', '/en/edit-collection/' . CollectionFixture::COLLECTION_PRIVATE, $values);

        // Extra fields: the form refuses them, nothing changes
        self::assertSame(['to_do', 'moon'], array_values((array) $this->database()->fetchAssociative('SELECT type, icon FROM collection WHERE id = :id', ['id' => CollectionFixture::COLLECTION_PRIVATE])));
    }

    public function testTheLibraryShowsTheLookAndTheOwnerSeesTheQuietLine(): void
    {
        $browser = $this->member();
        $this->database()->update('collection', ['icon' => 'moon', 'color' => 'purple'], ['id' => CollectionFixture::COLLECTION_PUBLIC]);

        $crawler = $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('h1 i, h1 svg'), 'A title stands without an icon (DESIGN.md)');
        self::assertSelectorExists('[data-testid="collection-counts-as-yours"]');

        $crawler = $browser->request('GET', '/en/puzzle-library/' . self::MEMBER);
        $mark = $crawler->filter('[data-collection="' . CollectionFixture::COLLECTION_PUBLIC . '"] .library-mark');
        self::assertStringContainsString('#8744b8', (string) $mark->attr('style'));
        self::assertCount(1, $mark->filter('.bi-moon'));

        // A list says what it is, in words; no "counts as yours" there
        $this->database()->update('collection', ['type' => 'to_do'], ['id' => CollectionFixture::COLLECTION_PUBLIC]);
        $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertSelectorNotExists('[data-testid="collection-counts-as-yours"]');
        self::assertSelectorTextContains('[data-testid="collection-type-name"]', 'To do');

        // Somebody else sees neither the line nor a way to change it
        $visitor = $browser;
        $visitor->restart();
        TestingLogin::asPlayer($visitor, PlayerFixture::PLAYER_REGULAR);
        $this->database()->update('collection', ['type' => 'owned'], ['id' => CollectionFixture::COLLECTION_PUBLIC]);
        $visitor->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="collection-counts-as-yours"]');
        self::assertSelectorTextContains('[data-testid="collection-type-name"]', 'Owned puzzles');
    }

    /**
     * The badges on a puzzle: "Ordered", any other list by its name - "In Collection" only for what the player owns. The
     * pickers wear the same looks
     */
    public function testABadgeNeverCallsAListTheCollection(): void
    {
        $browser = $this->member();
        $database = $this->database();
        $puzzleId = $database->fetchOne('SELECT puzzle_id FROM collection_item WHERE collection_id = :id ORDER BY id LIMIT 1', ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        self::assertIsString($puzzleId);
        $database->executeStatement('DELETE FROM collection_item WHERE player_id = :player AND puzzle_id = :puzzle AND collection_id IS DISTINCT FROM :list', ['player' => self::MEMBER, 'puzzle' => $puzzleId, 'list' => CollectionFixture::COLLECTION_STRIPE_TREFL]);

        foreach (['owned' => [true, false, false], 'ordered' => [false, true, false], 'to_do' => [false, false, true], 'sold' => [false, false, true]] as $type => [$owned, $ordered, $named]) {
            $database->update('collection', ['type' => $type], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
            $crawler = $browser->request('GET', '/en/puzzle/' . $puzzleId);
            self::assertResponseIsSuccessful();
            $badges = implode(' | ', $crawler->filter('.puzzle-pills-' . $puzzleId . ' .label-pill, .puzzle-status-toggle.is-on')->each(static fn (Crawler $badge): string => trim($badge->text())));
            self::assertSame($owned, str_contains($badges, 'In collection'), $type . ': ' . $badges);
            self::assertSame($ordered, str_contains($badges, 'Ordered'), $type . ': ' . $badges);
            self::assertSame($named, str_contains($badges, 'My Trefl Collection'), $type . ': ' . $badges);
        }

        $database->update('collection', ['type' => 'sold'], ['id' => CollectionFixture::COLLECTION_PUBLIC]);
        $crawler = $browser->request('GET', '/en/collections/' . $puzzleId . '/add');
        self::assertResponseIsSuccessful();
        $options = $crawler->filter('[data-symfony--ux-autocomplete--autocomplete-tom-select-options-value]')->attr('data-symfony--ux-autocomplete--autocomplete-tom-select-options-value');
        /** @var array{options: list<array<string, string>>} $options */
        $options = json_decode((string) $options, true, 512, JSON_THROW_ON_ERROR);
        $looks = array_column($options['options'], null, 'value');
        self::assertSame('bi bi-archive', $looks[CollectionFixture::COLLECTION_PUBLIC]['icon']);
        self::assertSame('#5b6579', $looks[CollectionFixture::COLLECTION_PUBLIC]['color']);
    }

    /**
     * TomSelect prints the options as HTML: a name typed by a player is escaped
     */
    public function testTheNamesOfThePeopleChosenAreEscaped(): void
    {
        $browser = $this->member();
        $this->database()->update('player', ['name' => '<img src=x onerror=alert(1)>'], ['id' => PlayerFixture::PLAYER_ADMIN]);
        $this->database()->update('collection', ['visibility' => 'shared'], ['id' => CollectionFixture::COLLECTION_PUBLIC]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ShareCollectionWith(self::MEMBER, CollectionFixture::COLLECTION_PUBLIC, PlayerFixture::PLAYER_ADMIN));

        $crawler = $browser->request('GET', '/en/edit-collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertResponseIsSuccessful();
        $options = (string) $crawler->filter('input[name="collection_form[players]"]')->attr('data-symfony--ux-autocomplete--autocomplete-tom-select-options-value');
        self::assertStringContainsString('&lt;img', $options);
        self::assertStringNotContainsString('<img', $options);
    }

    public function testTheMainCollectionGetsALookToo(): void
    {
        $browser = $this->member();
        $crawler = $browser->request('GET', '/en/edit-puzzle-collection/' . self::MEMBER, server: self::FRAME);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="edit_system_collection_form"]')->form();
        $browser->submit($form, ['edit_system_collection_form[icon]' => 'house', 'edit_system_collection_form[color]' => 'coral']);
        self::assertResponseRedirects();

        self::assertSame(['house', null], array_values((array) $this->database()->fetchAssociative('SELECT collection_icon, collection_color FROM player WHERE id = :id', ['id' => self::MEMBER])));
    }

    public function testAddToEventIsRefusedFromAListOfPuzzlesThePlayerDoesNotHave(): void
    {
        $browser = $this->member();
        $this->database()->update('collection', ['type' => 'ordered'], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);

        $browser->request('POST', '/en/selected-puzzles/add-to-event?from=' . CollectionFixture::COLLECTION_STRIPE_TREFL, [], server: self::FRAME);
        self::assertResponseStatusCodeSame(403);

        // From a To do list it is still there
        $this->database()->update('collection', ['type' => 'to_do'], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        $browser->request('POST', '/en/selected-puzzles/add-to-event?from=' . CollectionFixture::COLLECTION_STRIPE_TREFL, [], server: self::FRAME);
        self::assertResponseIsSuccessful();
    }

    private function member(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);

        return $browser;
    }

    private function share(string $collectionId, string $viewerId): void
    {
        $this->database()->executeStatement(
            'INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (gen_uuid_v7(), :owner, :collection, :viewer, ' . TestClock::SQL_NOW . ')',
            ['owner' => self::MEMBER, 'collection' => $collectionId, 'viewer' => $viewerId],
        );
    }

    /**
     * @return list<string>
     */
    private function viewers(string $collectionId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database()->fetchFirstColumn('SELECT viewer_id FROM collection_viewer WHERE collection_id = :id ORDER BY viewer_id', ['id' => $collectionId]);

        return $ids;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
