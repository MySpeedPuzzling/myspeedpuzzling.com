<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\SharedCollection\SharedCollectionSetup;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CollectionLevel;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Adding together" (docs/features/collections/types-and-look.md) on the pages: the owner gives a level, CHOSEN - who has no
 * membership - adds and removes on the collection's page, the adding page and in a puzzle's own window. What the handlers refuse
 * is AddingTogetherTest, who learns a name SharedCollectionCanaryTest.
 */
final class AddingTogetherPagesTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string OWNER = SharedCollectionSetup::OWNER;
    private const string LIST = SharedCollectionSetup::LIST;
    private const string CHOSEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string OWNERS = PuzzleFixture::PUZZLE_1000_04;
    private const string NEW = PuzzleFixture::PUZZLE_500_04;

    private const string LIST_URL = '/en/collection/' . self::LIST;
    private const string ADD_URL = self::LIST_URL . '/add-puzzles';
    private const string REMOVE_URL = '/en/shared-collection/' . self::LIST . '/remove';
    private const string SHARING_URL = '/en/who-can-see-collection/' . self::LIST;
    private const string STREAM = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';

    public function testTheOwnerGivesALevelAndWithoutAMembershipOnlyTakesItBack(): void
    {
        $browser = self::createClient();
        $database = $this->database();
        SharedCollectionSetup::share($database, self::CHOSEN, CollectionLevel::See);
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', self::SHARING_URL);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/' . self::CHOSEN . '/level"]');
        self::assertSame('see', $form->filter('option[selected]')->attr('value'));
        $browser->submit($form->form(), ['level' => 'manage']);
        self::assertResponseRedirects(self::SHARING_URL);
        self::assertSame('manage', $this->level());

        self::assertStringContainsString('Může spravovat', $browser->request('GET', str_replace('/en/', '/cs/', self::SHARING_URL))->filter('[data-testid="collection-sharing-level"]')->text());

        SharedCollectionSetup::endMembership($database);
        $crawler = $browser->request('GET', self::SHARING_URL);
        self::assertStringContainsString('only see', $crawler->filter('[data-testid="collection-sharing-level-help"]')->text());
        $level = $crawler->filter('[data-testid="collection-sharing-level"]');
        self::assertSame('manage', $level->filter('option[selected]')->attr('value'));
        self::assertSame(['add'], $level->filter('option[disabled]')->extract(['value']));
        $token = $crawler->filter('form[action$="/level"] input[name="_token"]')->attr('value');

        $browser->request('POST', self::SHARING_URL . '/' . self::CHOSEN . '/level', ['_token' => $token, 'level' => 'add']);
        self::assertSame('manage', $this->level(), 'Giving a level is part of the membership');
        $browser->request('POST', self::SHARING_URL . '/' . self::CHOSEN . '/level', ['_token' => $token, 'level' => 'see']);
        self::assertSame('see', $this->level(), 'Taking it back never is');

        // The main collection is never added to by anybody else
        SharedCollectionSetup::share($database, self::CHOSEN, CollectionLevel::See, null);
        $crawler = $browser->request('GET', '/en/who-can-see-collection/main');
        self::assertCount(1, $crawler->filter('[data-testid="collection-sharing-list"] li'));
        self::assertCount(0, $crawler->filter('[data-testid="collection-sharing-level"]'));
        $browser->request('POST', '/en/who-can-see-collection/main/' . self::CHOSEN . '/level', ['_token' => $token, 'level' => 'see']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlyTheOwnerChangesALevelAndNotWithoutAToken(): void
    {
        $browser = self::createClient();
        SharedCollectionSetup::share($this->database(), self::CHOSEN, CollectionLevel::Manage);
        $url = self::SHARING_URL . '/' . self::CHOSEN . '/level';

        TestingLogin::asPlayer($browser, self::OWNER);
        $browser->request('POST', $url, ['level' => 'see']);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($browser, self::CHOSEN);
        $token = $browser->request('GET', '/en/who-can-see-collection/main')->filter('input[name="_token"]')->first()->attr('value');
        $browser->request('POST', $url, ['_token' => $token, 'level' => 'add']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('manage', $this->level());
    }

    public function testEachLevelSeesItsButtonsOnTheCollectionsPage(): void
    {
        $browser = self::createClient();
        $database = $this->database();
        SharedCollectionSetup::share($database, self::CHOSEN, CollectionLevel::See);
        $database->update('collection_item', ['added_by_id' => self::CHOSEN, 'added_by_someone_else' => 'true', 'comment' => 'With the box'], ['collection_id' => self::LIST, 'puzzle_id' => self::OWNERS]);
        $on = [self::OWNERS, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_05];

        foreach ([['see', false, []], ['add', true, [self::OWNERS]], ['manage', true, $on]] as [$level, $adds, $removes]) {
            $database->update('collection_viewer', ['level' => $level], ['collection_id' => self::LIST]);
            TestingLogin::asPlayer($browser, self::CHOSEN);
            $crawler = $browser->request('GET', self::LIST_URL);

            self::assertCount($adds ? 1 : 0, $crawler->filter('[data-testid="shared-collection-add"]'), $level);
            self::assertEqualsCanonicalizing($removes, $crawler->filter('form[action="' . self::REMOVE_URL . '"] input[name="puzzleId"]')->extract(['value']), $level);
            self::assertSame(['Added by you'], $crawler->filter('[data-testid="collection-added-by"]')->extract(['_text']), $level);
            // Everything else stays the owner's
            self::assertCount(0, $crawler->filter('[data-testid="collection-done"], [data-controller~="puzzle-selection"], a[href*="/move"], a[href$="/edit"]'), $level);
        }

        self::assertStringContainsString('Its comment will be deleted too', implode('', $crawler->filter('form[action="' . self::REMOVE_URL . '"]')->each(static fn (Crawler $form): string => (string) $form->attr('data-turbo-confirm'))));

        // The owner's membership ended: seeing stays, and the buttons are gone
        SharedCollectionSetup::endMembership($database);
        TestingLogin::asPlayer($browser, self::CHOSEN);
        $crawler = $browser->request('GET', self::LIST_URL);
        self::assertStringContainsString(self::OWNERS, $crawler->html());
        self::assertCount(0, $crawler->filter('[data-testid="shared-collection-add"], form[action="' . self::REMOVE_URL . '"]'));
        $browser->request('GET', self::ADD_URL);
        self::assertResponseRedirects(self::LIST_URL);
    }

    public function testSearchingAddingAndTakingOffOnTheAddingPage(): void
    {
        $browser = self::createClient();
        SharedCollectionSetup::share($this->database(), self::CHOSEN, CollectionLevel::Add);
        TestingLogin::asPlayer($browser, self::CHOSEN);

        $crawler = $browser->request('GET', self::ADD_URL);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertCount(0, $crawler->filter('.ec-row'));

        $name = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => self::OWNERS]);
        self::assertIsString($name);
        $row = $browser->request('GET', self::ADD_URL, ['q' => $name])->filter('#shared-puzzle-' . self::LIST . '-' . self::OWNERS);
        self::assertStringContainsString('On the list', $row->text());
        self::assertCount(0, $row->filter('form'));

        $name = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => self::NEW]);
        self::assertIsString($name);
        $form = $browser->request('GET', self::ADD_URL, ['q' => $name])->filter('#shared-puzzle-' . self::LIST . '-' . self::NEW . ' form');
        $token = $form->filter('input[name="_token"]')->attr('value');
        $browser->request('POST', self::ADD_URL, ['_token' => $token, 'puzzleId' => self::NEW], server: ['HTTP_ACCEPT' => self::STREAM]);
        self::assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('target="shared-puzzle-' . self::LIST . '-' . self::NEW . '"', $stream);
        self::assertStringContainsString('name="row"', $stream);
        self::assertSame(self::CHOSEN, SharedCollectionSetup::item($this->database(), self::NEW)['added_by_id'] ?? null);

        $crawler = $browser->request('GET', self::ADD_URL);
        self::assertCount(1, $crawler->filter('.ec-row'), 'What they added');
        self::assertStringContainsString('Added by you', $browser->request('GET', self::LIST_URL)->filter('#library-collection-' . self::NEW)->text());

        $browser->request('POST', self::REMOVE_URL, ['_token' => $token, 'puzzleId' => self::NEW, 'row' => '1'], server: ['HTTP_ACCEPT' => self::STREAM]);
        self::assertResponseIsSuccessful();
        self::assertNull(SharedCollectionSetup::item($this->database(), self::NEW));

        // Without Turbo, and without a token
        $browser->request('POST', self::ADD_URL, ['_token' => $token, 'puzzleId' => self::NEW]);
        self::assertResponseRedirects(self::ADD_URL);
        $browser->request('POST', self::ADD_URL, ['puzzleId' => self::OWNERS]);
        self::assertResponseStatusCodeSame(403);
        $browser->request('POST', self::REMOVE_URL, ['puzzleId' => self::NEW]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheRightTakenWhileThePageIsOpenAndAPuzzleOnlyTheOwnerRemoves(): void
    {
        $browser = self::createClient();
        $database = $this->database();
        SharedCollectionSetup::share($database, self::CHOSEN, CollectionLevel::Manage);
        TestingLogin::asPlayer($browser, self::CHOSEN);
        $token = $browser->request('GET', self::LIST_URL)->filter('form[action="' . self::REMOVE_URL . '"] input[name="_token"]')->attr('value');
        $database->update('collection_item', ['custom_values' => '{"' . Uuid::uuid7()->toString() . '": "Cost a fortune"}'], ['collection_id' => self::LIST, 'puzzle_id' => self::OWNERS]);

        // No word of what is there - on the page before, and in the refusal
        self::assertStringNotContainsString('fortune', (string) $browser->getResponse()->getContent());
        $browser->request('POST', self::REMOVE_URL, ['_token' => $token, 'puzzleId' => self::OWNERS], server: ['HTTP_ACCEPT' => self::STREAM]);
        self::assertResponseStatusCodeSame(422);
        $refusal = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Only ' . PlayerFixture::PLAYER_WITH_STRIPE_NAME . ' can remove this puzzle.', $refusal);
        self::assertStringNotContainsString('action="remove"', $refusal);

        $browser->request('POST', self::REMOVE_URL, ['_token' => $token, 'puzzleId' => PuzzleFixture::PUZZLE_500_02], server: ['HTTP_ACCEPT' => self::STREAM]);
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('~target="collection-count">\s*<template>2 puzzles</template>~', (string) $browser->getResponse()->getContent());

        $database->update('collection_viewer', ['level' => 'see'], ['collection_id' => self::LIST]);
        foreach ([self::REMOVE_URL => PuzzleFixture::PUZZLE_1000_05, self::ADD_URL => self::NEW] as $url => $puzzleId) {
            $browser->request('POST', $url, ['_token' => $token, 'puzzleId' => $puzzleId], server: ['HTTP_ACCEPT' => self::STREAM]);
            self::assertResponseStatusCodeSame(422, $url);
            self::assertStringContainsString('You can no longer change this collection.', (string) $browser->getResponse()->getContent());
        }
        self::assertNotNull(SharedCollectionSetup::item($database, PuzzleFixture::PUZZLE_1000_05));
        self::assertNull(SharedCollectionSetup::item($database, self::NEW));
    }

    /**
     * Apart from their own collections - also from one of the same name - and never a choice of the picker, so never the
     * preselected one
     */
    public function testAPuzzlesWindowOffersTheListsSharedWithThem(): void
    {
        $browser = self::createClient();
        $database = $this->database();
        SharedCollectionSetup::share($database, self::CHOSEN, CollectionLevel::See);
        $database->insert('collection', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::CHOSEN, 'name' => 'My Trefl Collection', 'visibility' => 'private', 'created_at' => TestClock::sqlParameter()]);
        $window = '/en/collections/' . self::NEW . '/add';

        TestingLogin::asPlayer($browser, self::CHOSEN);
        self::assertCount(0, $browser->request('GET', $window)->filter('[data-testid="add-to-shared-collections"]'), 'Only seeing');

        $database->update('collection_viewer', ['level' => 'add'], ['collection_id' => self::LIST]);
        TestingLogin::asPlayer($browser, self::CHOSEN);
        $crawler = $browser->request('GET', $window);
        self::assertResponseIsSuccessful();
        $group = $crawler->filter('[data-testid="add-to-shared-collections"]');
        self::assertCount(1, $group->filter('li'));
        self::assertStringContainsString('My Trefl Collection', $group->text());
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $group->text());
        self::assertCount(0, $crawler->filter('form[name="collection_puzzle_action_form"] [data-testid="add-to-shared-collections"], form[name="collection_puzzle_action_form"] [value="' . self::LIST . '"]'));
        self::assertStringNotContainsString(self::LIST, implode('', $crawler->filter('form[name="collection_puzzle_action_form"]')->each(static fn (Crawler $form): string => $form->html())));

        $browser->submit($group->filter('form')->form());
        self::assertSame(self::CHOSEN, SharedCollectionSetup::item($database, self::NEW)['added_by_id'] ?? null);
        self::assertStringContainsString('Remove', $browser->request('GET', $window)->filter('[data-testid="add-to-shared-collections"]')->text());

        // Nor for anybody else
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $browser->request('GET', $window)->filter('[data-testid="add-to-shared-collections"]'));
    }

    /**
     * Who added is one statement, however many puzzles and people - and none while the owner added everything
     */
    public function testTheStatementsDoNotGrowWithWhatOthersAdded(): void
    {
        $browser = self::createClient();
        $database = $this->database();
        SharedCollectionSetup::share($database, self::CHOSEN, CollectionLevel::Manage);

        $count = function (string $viewer) use ($browser): int {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', self::LIST_URL);
            $this->startCountingQueries($browser);
            $browser->request('GET', self::LIST_URL);
            self::assertResponseIsSuccessful();

            return $this->queryCount($browser);
        };

        $before = [$count(self::OWNER), $count(self::CHOSEN)];
        $database->update('collection_item', ['added_by_id' => self::CHOSEN, 'added_by_someone_else' => 'true'], ['collection_id' => self::LIST, 'puzzle_id' => self::OWNERS]);
        $one = [$count(self::OWNER), $count(self::CHOSEN)];
        self::assertSame([$before[0] + 1, $before[1] + 1], $one);

        $database->update('collection_item', ['added_by_id' => PlayerFixture::PLAYER_REGULAR, 'added_by_someone_else' => 'true'], ['collection_id' => self::LIST, 'puzzle_id' => PuzzleFixture::PUZZLE_500_02]);
        $database->update('collection_item', ['added_by_id' => PlayerFixture::PLAYER_ADMIN, 'added_by_someone_else' => 'true'], ['collection_id' => self::LIST, 'puzzle_id' => PuzzleFixture::PUZZLE_1000_05]);
        self::assertSame($one, [$count(self::OWNER), $count(self::CHOSEN)]);
    }

    private function level(): mixed
    {
        return $this->database()->fetchOne('SELECT level FROM collection_viewer WHERE collection_id = :list AND viewer_id = :viewer', ['list' => self::LIST, 'viewer' => self::CHOSEN]);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
