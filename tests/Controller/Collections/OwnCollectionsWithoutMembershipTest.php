<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * PLAYER_REGULAR has two collections of their own and no membership: puzzles go to the main collection only, also from a
 * window opened before the membership ended. Out of an own collection there is always a way.
 */
final class OwnCollectionsWithoutMembershipTest extends WebTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string OWN = CollectionFixture::COLLECTION_FAVORITES;
    private const string IN_OWN = PuzzleFixture::PUZZLE_500_01;
    // In none of the player's collections
    private const string OUT_1 = PuzzleFixture::PUZZLE_6000;
    private const string OUT_2 = PuzzleFixture::PUZZLE_5000;
    private const array WINDOW = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
        $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = :player AND puzzle_id IN (:one, :two)', ['player' => self::PLAYER, 'one' => self::OUT_1, 'two' => self::OUT_2]);
        TestingLogin::asPlayer($this->browser, self::PLAYER);
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('refused')]
    public function testAnotherCollectionIsRefusedAndNothingIsLost(string $collection, array $server): void
    {
        $collections = $this->ownCollections();
        $url = '/en/collections/' . self::OUT_1 . '/add';

        $page = $this->post($url, $collection, $server);
        $this->assertRefused($page);
        self::assertSame([], $this->placesOf(self::OUT_1));
        self::assertSame($collections, $this->ownCollections());

        // Saved once more as it came back
        $this->browser->request('POST', $url, $page->filter('form[name="collection_puzzle_action_form"]')->form()->getPhpValues(), server: $server);
        self::assertSame(['main: My words'], $this->placesOf(self::OUT_1));
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function refused(): iterable
    {
        yield 'the window, an own collection' => [self::OWN, self::WINDOW];
        yield 'the window, a new one' => ['Brand new', self::WINDOW];
        yield 'the page, an own collection' => [self::OWN, []];
    }

    public function testTheWholeBoxFollowsTheSameRule(): void
    {
        $boxId = PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), [self::OUT_1, self::OUT_2]);
        $url = '/en/collections/' . self::OUT_1 . '/add';

        $page = $this->post($url, self::OWN, self::WINDOW, ['box' => $boxId]);
        $this->assertRefused($page);
        self::assertSame([$boxId], $page->filter('input[name="box"][checked]')->extract(['value']), 'the whole box stays chosen');
        self::assertSame([[], []], [$this->placesOf(self::OUT_1), $this->placesOf(self::OUT_2)]);

        $this->browser->request('POST', $url, $page->filter('form[name="collection_puzzle_action_form"]')->form()->getPhpValues(), server: self::WINDOW);
        self::assertSame([['main: My words'], ['main: My words']], [$this->placesOf(self::OUT_1), $this->placesOf(self::OUT_2)]);
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('refused')]
    public function testAPuzzleMovesToTheMainCollectionOnly(string $collection, array $server): void
    {
        $collection = $collection === self::OWN ? CollectionFixture::COLLECTION_PRIVATE : $collection;
        $collections = $this->ownCollections();
        $places = $this->placesOf(self::IN_OWN);
        $url = '/en/collections/' . self::IN_OWN . '/move?sourceCollectionId=' . self::OWN;

        $page = $this->post($url, $collection, $server);
        $this->assertRefused($page);
        self::assertSame($places, $this->placesOf(self::IN_OWN));
        self::assertSame($collections, $this->ownCollections());

        // The way out of an own collection
        $form = $page->filter('form[name="collection_puzzle_action_form"]')->form();
        $this->browser->request('POST', $form->getUri(), $form->getPhpValues(), server: $server);
        self::assertSame(['main: My words'], $this->placesOf(self::IN_OWN));
    }

    public function testAPuzzleIsTakenOutAndTheCollectionDeletedWithoutAMembership(): void
    {
        $this->browser->request('POST', '/en/collections/' . self::IN_OWN . '/remove', ['collectionId' => self::OWN]);
        self::assertSame([], $this->placesOf(self::IN_OWN));

        $this->browser->request('POST', '/en/delete-collection/' . self::OWN);
        self::assertNotContains(self::OWN, $this->ownCollections());
    }

    public function testAddPuzzleHereOnAnOwnCollectionOpensTheMembersWindow(): void
    {
        foreach (['web' => [], ...array_map(static fn (string $userAgent): array => ['HTTP_USER_AGENT' => $userAgent], NativeAppPurchaseCanaryTest::APP_USER_AGENTS)] as $platform => $server) {
            $page = $this->browser->request('GET', '/en/collection/' . self::OWN, server: $server);
            self::assertResponseIsSuccessful();
            $locked = $page->filter('.page-head [data-testid="add-puzzle-here-locked"]');
            self::assertSame('Add Puzzle (Members)', $locked->text(), $platform);
            self::assertSame(['button', '#membersExclusiveModal'], [$locked->nodeName(), $locked->attr('data-bs-target')]);
            self::assertCount(1, $page->filter('#membersExclusiveModal'));
            self::assertCount(0, $page->filter('a[href*="mode=collection&collection="]'));
        }

        $main = $this->browser->request('GET', '/en/puzzle-collection/' . self::PLAYER);
        self::assertCount(1, $main->filter('.page-head a[href*="mode=collection&collection=' . Collection::SYSTEM_ID . '"]'), 'the main collection is free');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $member = $this->browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertCount(1, $member->filter('.page-head a[href*="mode=collection&collection=' . CollectionFixture::COLLECTION_PUBLIC . '"]'), 'control: a member adds');
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $extra
     */
    private function post(string $url, string $collection, array $server, array $extra = []): Crawler
    {
        return $this->browser->request('POST', $url, [
            'collection_puzzle_action_form' => ['collection' => $collection, 'collectionVisibility' => 'private', 'comment' => 'My words'],
            ...$extra,
        ], server: $server);
    }

    private function assertRefused(Crawler $page): void
    {
        self::assertResponseStatusCodeSame(422);

        $form = $page->filter('form[name="collection_puzzle_action_form"]');
        self::assertStringContainsString('Adding to other collections needs a membership.', $form->filter('.invalid-feedback')->text());
        self::assertSame('Puzzle Collection', $form->filter('input#collection_puzzle_action_form_collection[disabled]')->attr('value'));
        self::assertSame([Collection::SYSTEM_ID], $form->filter('[name="collection_puzzle_action_form[collection]"]')->extract(['value']));
        self::assertSame('My words', $form->filter('[name="collection_puzzle_action_form[comment]"]')->text());
    }

    /**
     * @return list<mixed>
     */
    private function placesOf(string $puzzleId): array
    {
        return $this->database->fetchFirstColumn(
            "SELECT COALESCE(collection_id::text, 'main') || ': ' || COALESCE(comment, '-') FROM collection_item WHERE player_id = :player AND puzzle_id = :puzzle ORDER BY 1",
            ['player' => self::PLAYER, 'puzzle' => $puzzleId],
        );
    }

    /**
     * @return list<mixed>
     */
    private function ownCollections(): array
    {
        return $this->database->fetchFirstColumn('SELECT id FROM collection WHERE player_id = :player ORDER BY id', ['player' => self::PLAYER]);
    }
}
