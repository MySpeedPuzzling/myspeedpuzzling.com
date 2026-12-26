<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Somebody is taken off a list at once, and the message brings them back (docs/features/undo.md "People"). What may come back is
 * PutPeopleBackHandlersTest's; here: the answer the page gets, who is named in it, and an Undo that is refused.
 */
final class PeopleUndoTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PERSON = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string NAME = PlayerFixture::PLAYER_WITH_FAVORITES_NAME;
    private const string ALBUM = '018d0099-0000-0000-0000-0000000000aa';
    private const string DAY = '2025-03-04 05:06:07';
    private const string UNDO = '.floating-message form[data-undo]';
    private const array STREAM = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];

    private const array PAGES = [
        'private_profile_viewer' => '/en/who-can-see-my-profile',
        'collection_viewer' => '/en/who-can-see-collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL,
        'gallery_viewer' => '/en/my-galleries/' . self::ALBUM . '/people',
    ];

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->update('player', ['is_private' => 'false'], ['id' => self::OWNER]);

        foreach (['private_profile_viewer', 'collection_viewer', 'gallery_viewer'] as $table) {
            $this->database->delete($table, ['owner_id' => self::OWNER]);
        }

        TestingLogin::asPlayer($this->browser, self::OWNER);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lists(): iterable
    {
        yield 'private profile' => ['private_profile_viewer'];
        yield 'collection' => ['collection_viewer'];
        yield 'album' => ['gallery_viewer'];
    }

    #[DataProvider('lists')]
    public function testOnlyTheRowLeavesThePageAndComesBack(string $table): void
    {
        $this->seed($table, self::PERSON);
        $this->seed($table, PlayerFixture::PLAYER_ADMIN);
        $before = $this->rows($table);

        $page = $this->browser->request('GET', self::PAGES[$table]);
        self::assertCount(1, $page->filter('#people-list #person-' . self::PERSON));
        self::assertCount(1, $page->filter('#people-list-head'));
        $form = $this->removalOf($page, self::PERSON);
        self::assertNull($form->attr('data-turbo-confirm'), 'At once');

        $gone = $this->post($form);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->rows($table));
        self::assertCount(1, $gone->filter('turbo-stream[action="take_off"][target="person-' . self::PERSON . '"]:not([empties])'));
        self::assertStringContainsString('1', $gone->filter('turbo-stream[action="update"][target="people-list-head"]')->text());
        self::assertSame(self::NAME . ' is no longer on the list', $this->said($gone));

        $undo = $gone->filter(self::UNDO);
        $back = $this->post($undo);
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing($before, $this->rows($table));
        self::assertCount(1, $back->filter('turbo-stream[action="put_back"][target="person-' . self::PERSON . '"][within="people-list"]'));
        self::assertSame(self::NAME . ' is back on the list', $this->said($back));
        self::assertCount(0, $back->filter(self::UNDO));

        // Tapped twice: still one of them
        $this->post($undo);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $this->rows($table));
    }

    #[DataProvider('lists')]
    public function testTheLastOneLeavesTheEmptyListBehind(string $table): void
    {
        $this->seed($table, self::PERSON);

        $gone = $this->post($this->removalOf($this->browser->request('GET', self::PAGES[$table]), self::PERSON));

        self::assertCount(1, $gone->filter('turbo-stream[action="take_off"][empties="people-list"] .nothing-here'));
    }

    #[DataProvider('lists')]
    public function testAHiddenPuzzlerIsNamedAsInTheRow(string $table): void
    {
        $this->seed($table, PlayerFixture::PLAYER_PRIVATE);

        $page = $this->browser->request('GET', self::PAGES[$table]);
        $row = $page->filter('#person-' . PlayerFixture::PLAYER_PRIVATE)->text();
        $gone = $this->post($this->removalOf($page, PlayerFixture::PLAYER_PRIVATE));

        $name = str_replace(' is no longer on the list', '', $this->said($gone));
        self::assertStringStartsWith('Hidden Puzzler #', $name);
        self::assertStringContainsString($name, $row);
        self::assertStringNotContainsString('Jane', (string) $this->browser->getResponse()->getContent());
    }

    #[DataProvider('lists')]
    public function testWithoutScriptsThePageIsOpenedAgainWithTheSameUndo(string $table): void
    {
        $this->seed($table, self::PERSON);

        $this->browser->submit($this->removalOf($this->browser->request('GET', self::PAGES[$table]), self::PERSON)->form());
        self::assertResponseRedirects(self::PAGES[$table]);
        $page = $this->browser->followRedirect();
        self::assertSame(self::NAME . ' is no longer on the list', $this->said($page));

        $this->browser->submit($page->filter(self::UNDO)->form());
        self::assertResponseRedirects(self::PAGES[$table]);
        self::assertSame(self::NAME . ' is back on the list', $this->said($this->browser->followRedirect()));
        self::assertCount(1, $this->rows($table));
    }

    #[DataProvider('lists')]
    public function testARefusedUndoSaysNothingAboutAnybody(string $table): void
    {
        $this->seed($table, self::PERSON);
        $undo = $this->post($this->removalOf($this->browser->request('GET', self::PAGES[$table]), self::PERSON))->filter(self::UNDO);

        // Blocked since
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new BlockUser(self::OWNER, self::PERSON));
        $this->assertRefusedQuietly($undo);

        // The message of another player who signed in on the same phone
        $this->database->delete('user_block', ['blocker_id' => self::OWNER]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->assertRefusedQuietly($undo);
        self::assertSame([], $this->rows($table));
    }

    #[DataProvider('lists')]
    public function testSomebodyWhoWasNotOnTheListIsNotNamed(string $table): void
    {
        $this->seed($table, self::PERSON);
        $form = $this->removalOf($this->browser->request('GET', self::PAGES[$table]), self::PERSON);

        $gone = $this->browser->request(
            'POST',
            str_replace(self::PERSON, PlayerFixture::PLAYER_REGULAR, (string) $form->attr('action')),
            ['_token' => $form->filter('input[name="_token"]')->attr('value')],
            server: self::STREAM,
        );

        self::assertSame('Removed from the list', $this->said($gone));
        self::assertCount(0, $gone->filter(self::UNDO));
        self::assertCount(1, $this->rows($table));
    }

    public function testNoUndoThatWouldBeRefused(): void
    {
        $this->seed('private_profile_viewer', self::PERSON);
        $form = $this->removalOf($this->browser->request('GET', self::PAGES['private_profile_viewer']), self::PERSON);
        $this->database->delete('membership', ['player_id' => self::OWNER]);

        $gone = $this->post($form);

        self::assertSame(self::NAME . ' is no longer on the list', $this->said($gone));
        self::assertCount(0, $gone->filter(self::UNDO));
        self::assertSame([], $this->rows('private_profile_viewer'));
    }

    /**
     * A full list has no form to add anybody: the page is opened again, with room for one
     */
    public function testAFullListIsOpenedAgain(): void
    {
        $this->seed('collection_viewer', self::PERSON);

        for ($i = 1; $i < CollectionViewer::MAX_PER_COLLECTION; $i++) {
            $playerId = Uuid::uuid7()->toString();
            $this->database->executeStatement(
                'INSERT INTO player (id, code, registered_at) VALUES (:id, :code, ' . TestClock::SQL_NOW . ')',
                ['id' => $playerId, 'code' => 'f' . substr($playerId, -10)],
            );
            $this->seed('collection_viewer', $playerId);
        }

        $page = $this->browser->request('GET', self::PAGES['collection_viewer']);
        self::assertCount(0, $page->selectButton('Add'));
        $this->post($this->removalOf($page, self::PERSON));

        self::assertResponseRedirects(self::PAGES['collection_viewer']);
        $page = $this->browser->followRedirect();
        self::assertCount(1, $page->selectButton('Add'));
        self::assertCount(1, $page->filter(self::UNDO));
    }

    public function testAFavoriteComesBackOnThePageItWasTappedOn(): void
    {
        $profile = '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR;
        TestingLogin::asPlayer($this->browser, self::PERSON);

        $this->browser->request('GET', '/en/remove-player-from-favorites/' . PlayerFixture::PLAYER_REGULAR . '?return=' . rawurlencode($profile));
        self::assertResponseRedirects($profile);
        $page = $this->browser->followRedirect();
        self::assertSame('John Doe is no longer in your favorites', $this->said($page));
        self::assertGreaterThan(0, $page->filter('.player-head-actions a[href*="/en/add-player-to-favorites/"]')->count());

        $undo = $page->filter(self::UNDO);
        $this->post($undo, ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects($profile);
        $page = $this->browser->followRedirect();
        self::assertSame('John Doe is back in your favorites', $this->said($page));
        self::assertGreaterThan(0, $page->filter('.player-head-actions a[href*="/en/remove-player-from-favorites/"]')->count());

        // From a foreign page: its origin alone, not the address the test's browser came from
        $this->browser->getHistory()->clear();
        $this->post($undo, ['HTTP_ORIGIN' => 'https://evil.example']);
        self::assertResponseStatusCodeSame(409);
    }

    public function testSomebodyLeavesTheComparisonFromTheirProfileAndComesBack(): void
    {
        $profile = '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN;
        $before = $this->lineUp();

        $this->browser->request('POST', '/en/compare/remove', ['_token' => 'csrf-token', 'subject' => 'p-' . PlayerFixture::PLAYER_ADMIN, 'return' => $profile], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects($profile);
        $page = $this->browser->followRedirect();
        self::assertStringEndsWith(' is no longer in your comparison', $this->said($page));

        $this->post($page->filter(self::UNDO), ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects($profile);
        self::assertStringEndsWith(' is back in your comparison', $this->said($this->browser->followRedirect()));
        self::assertSame($before, $this->lineUp());
    }

    private function seed(string $table, string $personId): void
    {
        $columns = ['private_profile_viewer' => '', 'collection_viewer' => ', collection_id, level', 'gallery_viewer' => ', gallery_id'][$table] ?? '';
        $values = ['private_profile_viewer' => '', 'collection_viewer' => ", '" . CollectionFixture::COLLECTION_STRIPE_TREFL . "', 'manage'", 'gallery_viewer' => ", '" . self::ALBUM . "'"][$table] ?? '';

        if ($table === 'gallery_viewer' && $this->database->fetchOne('SELECT 1 FROM gallery WHERE id = :id', ['id' => self::ALBUM]) === false) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(
                new CreateGallery(self::ALBUM, self::OWNER, 'Album', null, GalleryVisibility::Chosen, privateOwnerConfirmed: true),
            );
        }

        $this->database->executeStatement(
            "INSERT INTO {$table} (id, owner_id, viewer_id, added_at{$columns}) VALUES (gen_uuid_v7(), :owner, :viewer, :day{$values})",
            ['owner' => self::OWNER, 'viewer' => $personId, 'day' => self::DAY],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $table): array
    {
        $level = $table === 'collection_viewer' ? ', level' : '';

        return $this->database->fetchAllAssociative("SELECT viewer_id, added_at{$level} FROM {$table} WHERE owner_id = :owner", ['owner' => self::OWNER]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lineUp(): array
    {
        return $this->database->fetchAllAssociative('SELECT id, subject_player_id, subject_team_id, added_at FROM comparison_subject WHERE player_id = :owner ORDER BY id', ['owner' => self::OWNER]);
    }

    private function removalOf(Crawler $page, string $personId): Crawler
    {
        self::assertResponseIsSuccessful();

        return $page->filter('#person-' . $personId . ' form[action$="/' . $personId . '/remove"]');
    }

    /**
     * @param array<string, string> $server
     */
    private function post(Crawler $form, array $server = []): Crawler
    {
        self::assertCount(1, $form);
        $pairs = $form->filter('input[type="hidden"]')->each(static fn (Crawler $input): string => rawurlencode((string) $input->attr('name')) . '=' . rawurlencode((string) $input->attr('value')));
        parse_str(implode('&', $pairs), $fields);

        return $this->browser->request('POST', (string) $form->attr('action'), $fields, server: $server + self::STREAM);
    }

    private function assertRefusedQuietly(Crawler $undo): void
    {
        $this->post($undo);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('', $this->browser->getResponse()->getContent());
    }

    private function said(Crawler $page): string
    {
        return trim($page->filter('turbo-stream .floating-message-text, .floating-message[data-flash] .floating-message-text')->text());
    }
}
