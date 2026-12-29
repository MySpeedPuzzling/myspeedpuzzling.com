<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use SpeedPuzzling\Web\Tests\SharedCollection\SharedCollectionSetup;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * What is finished on a To do, Ordered or Wishlist list, and the best times on a Practice list, are for the owner only
 * (docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)"): her solves may be private or hidden, and a
 * public or shared list must not open them - not by name, not by a word, and **not by a count that does not match the
 * list**. Add every new surface that shows a collection or counts what is in it.
 *
 * Cast: OWNER = PLAYER_WITH_STRIPE; her "My Trefl Collection" (COLLECTION_STRIPE_TREFL) holds PUZZLE_1000_04, 500_02 and
 * 1000_05 - the first one is finished, so everybody else sees two. CHOSEN = PLAYER_WITH_FAVORITES.
 */
final class DoneItemsPrivacyCanaryTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string CHOSEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string LIST = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string FINISHED = PuzzleFixture::PUZZLE_1000_04;
    private const string OPEN = PuzzleFixture::PUZZLE_500_02;

    private const string LIST_URL = '/en/collection/' . self::LIST;
    private const string LIBRARY_URL = '/en/puzzle-library/' . self::OWNER;

    /**
     * @return iterable<string, array{string}>
     */
    public static function typesWithDone(): iterable
    {
        yield 'To do' => ['to_do'];
        yield 'Ordered' => ['ordered'];
        yield 'Wishlist' => ['wishlist'];
    }

    #[DataProvider('typesWithDone')]
    public function testAFinishedPuzzleIsNotThereForAnybodyButTheOwner(string $type): void
    {
        $browser = self::createClient();
        $this->becomes($type, 'public');

        foreach (['a guest' => null, 'a stranger' => PlayerFixture::PLAYER_ADMIN, 'a chosen player' => self::CHOSEN] as $who => $viewer) {
            if ($viewer === self::CHOSEN) {
                $this->shareWithTheChosenOne();
            }

            $this->signIn($browser, $viewer);
            $page = $this->page($browser, self::LIST_URL);
            self::assertStringContainsString(self::OPEN, $page, 'No canary: ' . $who . ' does not see the list.');
            self::assertStringNotContainsString(self::FINISHED, $page, $who);
            self::assertStringNotContainsString('collection-done', $page, $who);
            self::assertStringNotContainsString('collection-all-done', $page, $who);
            self::assertSame(2, $this->countOnThePage($browser), $who);
            $fetched = CollectionListAnswers::everything($browser, self::LIST_URL, [self::OPEN, self::FINISHED]);
            self::assertStringContainsString(self::OPEN, $fetched, 'No canary: ' . $who . ' does not get the list.');
            self::assertStringNotContainsString(self::FINISHED, $fetched, $who);
            self::assertSame(2, $this->countOnTheCard($browser, self::LIBRARY_URL), $who);
        }

        // "Shared with you" in the chosen player's own library
        self::assertSame(2, $this->countOnTheCard($browser, '/en/puzzle-library/' . self::CHOSEN));

        $this->authenticate($browser, self::CHOSEN);
        self::assertSame([2, false], $this->apiItems($browser, '/api/v1/players/' . self::OWNER . '/collections/' . self::LIST . '/items'));
        $browser->request('GET', '/api/v1/players/' . self::OWNER . '/library');
        self::assertSame(2, $this->apiCount($browser));

        // Every puzzle finished: an empty list says nothing about why
        $this->database()->executeStatement('UPDATE collection_item SET done_at = ' . TestClock::SQL_NOW . ' WHERE collection_id = :list', ['list' => self::LIST]);
        $this->signIn($browser, self::CHOSEN);
        $page = $this->page($browser, self::LIST_URL);
        self::assertStringContainsString('No puzzles', $page);
        self::assertStringNotContainsString('collection-all-done', $page);
        self::assertStringNotContainsString('collection-done', $page);
    }

    /**
     * "Adding together": at the highest level the finished puzzle is still not there - it is offered to add like any other
     */
    #[DataProvider('typesWithDone')]
    public function testAPersonWhoManagesTheListDoesNotSeeWhatIsFinished(string $type): void
    {
        $browser = self::createClient();
        $this->becomes($type, 'shared');

        $pages = SharedCollectionSetup::whatAManagerGets($browser, self::CHOSEN, self::LIST, self::FINISHED, PuzzleFixture::PUZZLE_500_04);
        foreach ($pages as $where => $content) {
            self::assertStringNotContainsString('collection-done', $content, $where);
            self::assertStringNotContainsString('On the list', $content, $where);
        }

        self::assertStringNotContainsString(self::FINISHED, $pages['/en/collection/' . self::LIST], 'the page');
        // Found by the search and in its own window, it can be added like a new one
        $search = (string) array_first(array_filter($pages, static fn (string $where): bool => str_contains($where, 'add-puzzles'), ARRAY_FILTER_USE_KEY));
        self::assertMatchesRegularExpression('~id="shared-puzzle-' . self::LIST . '-' . self::FINISHED . '">\s*<form~', $search);
        self::assertMatchesRegularExpression('~id="shared-puzzle-' . self::LIST . '-' . self::FINISHED . '">\s*<form~', $pages['/en/collections/' . self::FINISHED . '/add']);
        self::assertStringNotContainsString(self::FINISHED, $pages['/api/v1/players/' . self::OWNER . '/collections/' . self::LIST . '/items'], 'the API');
    }

    #[DataProvider('typesWithDone')]
    public function testTheOwnerSeesWhatIsFinishedInItsSectionAndTheSameCounts(string $type): void
    {
        $browser = self::createClient();
        $this->becomes($type, 'public');

        $this->signIn($browser, self::OWNER);
        $page = $this->page($browser, self::LIST_URL);
        $crawler = $browser->getCrawler();
        self::assertCount(1, $crawler->filter('[data-testid="collection-done"] a[href$="' . self::FINISHED . '"]:not([tabindex])'));
        self::assertStringNotContainsString('id="library-collection-' . self::FINISHED . '"', $page);
        self::assertStringContainsString(['to_do' => '1 of 3 done', 'ordered' => '1 of 3 arrived', 'wishlist' => 'Got 1 of 3'][$type] ?? '', $crawler->filter('[data-testid="collection-done"] .fold-note')->text());
        self::assertSame(2, $this->countOnThePage($browser));
        self::assertSame(2, $this->countOnTheCard($browser, self::LIBRARY_URL));

        $this->authenticate($browser, self::OWNER);
        self::assertSame([2, false], $this->apiItems($browser, '/api/v1/me/collections/' . self::LIST . '/items'));

        $this->database()->executeStatement('UPDATE collection_item SET done_at = ' . TestClock::SQL_NOW . ' WHERE collection_id = :list', ['list' => self::LIST]);
        $this->signIn($browser, self::OWNER);
        self::assertStringContainsString('collection-all-done', $this->page($browser, self::LIST_URL));
    }

    /**
     * A type without a Done section shows every item again - to everybody, nothing says it was finished once.
     */
    public function testAListThatBecameMyPuzzlesShowsEverything(): void
    {
        $browser = self::createClient();
        $this->becomes('owned', 'public');

        $page = $this->page($browser, self::LIST_URL);
        self::assertStringContainsString(self::FINISHED, $page);
        self::assertStringNotContainsString('collection-done', $page);
        self::assertSame(3, $this->countOnThePage($browser));
    }

    public function testPracticeTellsTheOwnersTimesToTheOwnerOnly(): void
    {
        $browser = self::createClient();
        $this->becomes('practice', 'public');
        $this->database()->update('puzzle_solving_time', ['player_id' => self::OWNER, 'puzzle_id' => self::FINISHED, 'seconds_to_solve' => 4321], ['id' => PuzzleSolvingTimeFixture::TIME_01]);

        $this->signIn($browser, self::OWNER);
        $page = $this->page($browser, self::LIST_URL);
        self::assertSame(3, substr_count($page, 'data-testid="collection-practice"'));
        self::assertStringContainsString('01:12:01', $page);
        self::assertStringContainsString('1 attempt', $page);
        self::assertStringContainsString('No attempt yet', $page);

        foreach ([null, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            $this->signIn($browser, $viewer);
            $page = $this->page($browser, self::LIST_URL);
            self::assertStringContainsString(self::FINISHED, $page);
            self::assertStringNotContainsString('collection-practice', $page);
            self::assertStringNotContainsString('01:12:01', $page);
        }
    }

    private function becomes(string $type, string $visibility): void
    {
        $this->database()->update('collection', ['type' => $type, 'visibility' => $visibility], ['id' => self::LIST]);
        $this->database()->update('collection_item', ['done_at' => TestClock::sqlParameter()], ['id' => CollectionItemFixture::ITEM_17]);
    }

    private function shareWithTheChosenOne(): void
    {
        $this->database()->update('collection', ['visibility' => 'shared'], ['id' => self::LIST]);
        $this->database()->insert('collection_viewer', [
            'id' => Uuid::uuid7()->toString(),
            'owner_id' => self::OWNER,
            'collection_id' => self::LIST,
            'viewer_id' => self::CHOSEN,
            'added_at' => TestClock::sqlParameter(),
        ]);
    }

    private function countOnThePage(KernelBrowser $browser): int
    {
        return (int) $browser->getCrawler()->filter('#collection-count')->text();
    }

    /**
     * The number on the list's row of a library page and in "Shared with you", for the eye and in words
     */
    private function countOnTheCard(KernelBrowser $browser, string $libraryUrl): int
    {
        $this->page($browser, $libraryUrl);
        $row = $browser->getCrawler()->filter('.library-row:has(a[href="' . self::LIST_URL . '"])');
        self::assertCount(1, $row, $libraryUrl);
        $count = (int) $row->filter('.library-count [aria-hidden="true"]')->text();
        self::assertStringStartsWith($count . ' puzzle', $row->filter('.library-count .visually-hidden')->text());

        return $count;
    }

    /**
     * @return array{int, bool} how many, and whether the finished one is among them
     */
    private function apiItems(KernelBrowser $browser, string $url): array
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $content = (string) $browser->getResponse()->getContent();
        $answer = json_decode($content, true);
        self::assertIsArray($answer);
        self::assertIsInt($answer['count'] ?? null);
        self::assertIsArray($answer['items'] ?? null);
        self::assertCount($answer['count'], $answer['items']);

        return [$answer['count'], str_contains($content, self::FINISHED)];
    }

    /**
     * The list's count where the API lists collections
     */
    private function apiCount(KernelBrowser $browser): int
    {
        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertIsArray($answer);
        self::assertIsArray($answer['collections'] ?? null);

        foreach ($answer['collections'] as $collection) {
            self::assertIsArray($collection);

            if ($collection['collection_id'] === self::LIST) {
                $count = $collection['item_count'] ?? null;
                self::assertIsInt($count);

                return $count;
            }
        }

        self::fail('No canary: the list is not in the answer.');
    }

    private function signIn(KernelBrowser $browser, null|string $playerId): void
    {
        $browser->setServerParameters([]);
        $browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }
    }

    private function authenticate(KernelBrowser $browser, string $playerId): void
    {
        $this->signIn($browser, null);
        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken($browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, $playerId, ['collections:read']));
    }

    private function page(KernelBrowser $browser, string $url): string
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $browser->getResponse()->getContent();
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
